<?php
/**
 * Stage 1 - Structural extraction (deterministic, no LLM).
 *
 * Usage: php extract.php <laravel_root> [extra_schema.sql ...]
 *
 * Reads the app's source files directly (the app is never booted) and prints one JSON document:
 *   - endpoints:  every route plus the facts found in its handler (controller method or closure)
 *   - models:     every model/table found in model classes, migrations and SQL schema files
 *   - middleware: what each custom middleware alias (from app/Http/Kernel.php) checks
 */

require __DIR__ . '/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard as Printer;

const HTTP_VERBS = ['get', 'post', 'put', 'patch', 'delete'];
const STATE_FIELDS = ['status', 'state'];
const OWNER_COLUMNS = ['user_id', 'owner_id', 'customer_id'];

// Route::apiResource / Route::resource -> the routes Laravel creates for them
const RESOURCE_ACTIONS = [
    'index'   => ['GET',    ''],
    'create'  => ['GET',    '/create'],          // resource only (HTML form)
    'store'   => ['POST',   ''],
    'show'    => ['GET',    '/{id}'],
    'edit'    => ['GET',    '/{id}/edit'],       // resource only (HTML form)
    'update'  => ['PUT',    '/{id}'],
    'destroy' => ['DELETE', '/{id}'],
];
const API_RESOURCE_ACTIONS = ['index', 'store', 'show', 'update', 'destroy'];

$root = rtrim($argv[1] ?? '', '/\\');
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "usage: php extract.php <laravel_root> [extra_schema.sql ...]\n");
    exit(1);
}
$extraSql = array_slice($argv, 2);

$parser  = (new ParserFactory())->createForNewestSupportedVersion();
$finder  = new NodeFinder();
$printer = new Printer();

/* ------------------------------------------------------------------ helpers */

function literal(?Node $node)
{
    if ($node instanceof Node\Scalar\String_) return $node->value;
    if ($node instanceof Node\Scalar\Int_) return $node->value;
    if ($node instanceof Expr\ClassConstFetch && $node->class instanceof Node\Name) return $node->class->getLast();
    if ($node instanceof Expr\Array_) {
        $out = [];
        foreach ($node->items as $item) {
            if ($item !== null) $out[] = literal($item->value);
        }
        return $out;
    }
    return null;
}

/**
 * Parse PHP code and resolve class names to their full names, using the file's namespace and
 * `use` lines: "Api\ProfileController::class" -> "App\Http\Controllers\Api\ProfileController".
 * Two controllers with the same short name in different folders can then be told apart.
 */
function parseResolved($parser, string $code): array
{
    $traverser = new NodeTraverser();
    $traverser->addVisitor(new NameResolver());
    return $traverser->traverse($parser->parse($code) ?? []);
}

/** "App\Http\Controllers\OrderController" -> "OrderController" */
function shortClass(string $name): string
{
    $parts = preg_split('/\\\\+/', trim($name, '\\'));
    return end($parts);
}

/** Turn Route::a()->b()->c() into [[a,args],[b,args],[c,args]]; null if not a Route chain. */
function flattenRouteChain(Expr $expr): ?array
{
    $calls = [];
    while ($expr instanceof Expr\MethodCall) {
        array_unshift($calls, [$expr->name->toString(), $expr->args]);
        $expr = $expr->var;
    }
    if ($expr instanceof Expr\StaticCall && $expr->class instanceof Node\Name && $expr->class->getLast() === 'Route') {
        array_unshift($calls, [$expr->name->toString(), $expr->args]);
        return $calls;
    }
    return null;
}

function joinPath(string $prefix, string $path): string
{
    $full = trim($prefix, '/') . '/' . trim($path, '/');
    return '/' . trim($full, '/');
}

/** Simple English singular: "orders" -> "order", "categories" -> "category", "boxes" -> "box". */
function singular(string $word): string
{
    if (str_ends_with($word, 'ies')) return substr($word, 0, -3) . 'y';
    if (preg_match('/(s|x|z|ch|sh)es$/', $word)) return substr($word, 0, -2);
    if (str_ends_with($word, 's') && !str_ends_with($word, 'ss')) return substr($word, 0, -1);
    return $word;
}

/** "orders" -> "Order", "order_items" -> "OrderItem" (used when no model class names the table). */
function tableToModel(string $table): string
{
    return str_replace(' ', '', ucwords(str_replace('_', ' ', singular($table))));
}

/** Laravel's default table for a model class: "OrderItem" -> "order_items", "API1Users" -> "a_p_i1_users". */
function modelToTable(string $class): string
{
    $snake = strtolower(preg_replace('/(.)(?=[A-Z])/u', '$1_', $class));
    if (str_ends_with($snake, 's')) return $snake;
    if (str_ends_with($snake, 'y') && !preg_match('/[aeiou]y$/', $snake)) return substr($snake, 0, -1) . 'ies';
    return $snake . 's';
}

/** Every PHP file under a folder (recursively). */
function phpFiles(string $dir): array
{
    if (!is_dir($dir)) return [];
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && $f->getExtension() === 'php') $out[] = $f->getPathname();
    }
    sort($out);
    return $out;
}

function relPath(string $root, string $path): string
{
    return str_replace('\\', '/', ltrim(substr($path, strlen($root)), '/\\'));
}

/* ------------------------------------------------------------------ routes */

/**
 * Work out which controller method (or closure) a route points to.
 * Handles every common Laravel style:
 *   [OrderController::class, 'show']            array (Laravel 8+)
 *   'App\Http\Controllers\OrderController@show'  string (Laravel <= 7, still common)
 *   OrderController::class                       invokable controller (__invoke)
 *   'show'  inside Route::controller(X::class)   controller group (Laravel 9+)
 *   function (Request $r) { ... }                closure route
 */
function resolveHandler(?Node $node, ?string $groupController, ?string $namespace): array
{
    $method = fn (string $fqcn, string $action) =>
        ['kind' => 'method', 'controller' => shortClass($fqcn), 'fqcn' => ltrim($fqcn, '\\'), 'action' => $action];

    if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
        return ['kind' => 'closure', 'node' => $node];
    }
    if ($node instanceof Expr\Array_ && isset($node->items[0])) {
        $cls = $node->items[0]->value;
        $act = isset($node->items[1]) ? literal($node->items[1]->value) : '__invoke';
        if ($cls instanceof Expr\ClassConstFetch && $cls->class instanceof Node\Name) {
            return $method($cls->class->toString(), (string) $act);
        }
        if ($cls instanceof Node\Scalar\String_) {
            return $method(qualify($cls->value, $namespace), (string) $act);
        }
    }
    if ($node instanceof Expr\ClassConstFetch && $node->class instanceof Node\Name) {
        return $method($node->class->toString(), '__invoke');
    }
    if ($node instanceof Node\Scalar\String_) {
        $value = $node->value;
        if (str_contains($value, '@')) {
            [$cls, $act] = explode('@', $value, 2);
            return $method(qualify($cls, $namespace), $act);
        }
        if ($groupController !== null) {
            return $method($groupController, $value);
        }
    }
    return ['kind' => 'unknown'];
}

/** A controller written as a string: add the group namespace if it has none of its own. */
function qualify(string $class, ?string $namespace): string
{
    $class = ltrim($class, '\\');
    if ($namespace === null || str_starts_with($class, 'App\\')) return $class;
    return trim($namespace, '\\') . '\\' . $class;
}

function makeRoute(string $verb, string $full, array $handler, array $mw, int $line, string $file = 'routes/api.php'): array
{
    preg_match_all('/\{(\w+)\??\}/', $full, $m);
    $route = [
        'id'           => "$verb $full",
        'method'       => $verb,
        'path'         => $full,
        'path_params'  => $m[1],
        'controller'   => $handler['controller'] ?? null,
        'controller_fqcn' => $handler['fqcn'] ?? null,
        'action'       => $handler['action'] ?? null,
        'handler_kind' => $handler['kind'],
        'middleware'   => array_values(array_unique($mw)),
        'has_id_param' => count($m[1]) > 0,
        'routes_file'  => $file,
        'routes_line'  => $line,
    ];
    if ($handler['kind'] === 'closure') $route['_closure'] = $handler['node'];
    return $route;
}

/** Expand Route::apiResource('orders', OrderController::class) into its routes. */
function resourceRoutes(string $name, array $args, array $chain, bool $api, string $prefix, array $mw, int $line, string $file): array
{
    $cnode = $args[1]->value ?? null;
    $controller = $cnode instanceof Expr\ClassConstFetch && $cnode->class instanceof Node\Name
        ? $cnode->class->toString() : (isset($args[1]) ? literal($args[1]->value) : null);
    $actions = $api ? API_RESOURCE_ACTIONS : array_keys(RESOURCE_ACTIONS);
    foreach ($chain as [$cname, $cargs]) {
        $list = isset($cargs[0]) ? (array) literal($cargs[0]->value) : [];
        if ($cname === 'only')   $actions = array_values(array_intersect($actions, $list));
        if ($cname === 'except') $actions = array_values(array_diff($actions, $list));
        if ($cname === 'middleware') $mw = array_merge($mw, $list);
    }

    // 'users.posts' (nested) -> /users/{user}/posts/{post}
    $segments = explode('.', $name);
    $base = '';
    foreach (array_slice($segments, 0, -1) as $parent) {
        $base .= '/' . $parent . '/{' . str_replace('-', '_', singular($parent)) . '}';
    }
    $last = end($segments);
    $base .= '/' . $last;
    $param = str_replace('-', '_', singular($last));

    $routes = [];
    foreach ($actions as $action) {
        [$verb, $suffix] = RESOURCE_ACTIONS[$action];
        $path = joinPath($prefix, $base . str_replace('{id}', '{' . $param . '}', $suffix));
        $handler = ['kind' => 'method', 'controller' => is_string($controller) ? shortClass($controller) : null,
                    'fqcn' => is_string($controller) ? ltrim($controller, '\\') : null, 'action' => $action];
        $routes[] = makeRoute($verb, $path, $handler, $mw, $line, $file) + ['from_resource' => true];
    }
    return $routes;
}

function walkRoutes(array $stmts, string $prefix, array $middleware, ?string $controller, ?string $namespace,
                    string $file, array &$routes): void
{
    foreach ($stmts as $stmt) {
        if (!$stmt instanceof Node\Stmt\Expression) continue;
        $chain = flattenRouteChain($stmt->expr);
        if ($chain === null) continue;

        $p = $prefix;
        $mw = $middleware;
        $ctrl = $controller;
        $ns = $namespace;
        $group = null;
        $route = null;
        $resource = null;

        foreach ($chain as $i => [$name, $args]) {
            $first = isset($args[0]) ? literal($args[0]->value) : null;
            if ($name === 'prefix') {
                $p = joinPath($prefix, (string) $first);
            } elseif ($name === 'middleware') {
                $mw = array_merge($mw, (array) $first);
            } elseif ($name === 'controller') {
                $cnode = $args[0]->value ?? null;
                if ($cnode instanceof Expr\ClassConstFetch && $cnode->class instanceof Node\Name) $ctrl = $cnode->class->toString();
                elseif (is_string($first)) $ctrl = qualify($first, $ns);
            } elseif ($name === 'namespace') {
                $ns = is_string($first) ? qualify($first, $ns) : $ns;
            } elseif ($name === 'group') {
                // Route::group(['prefix' => 'v1', 'middleware' => [...], 'namespace' => 'Api'], function () {...})
                if (($args[0]->value ?? null) instanceof Expr\Array_ && isset($args[1])) {
                    foreach ($args[0]->value->items as $item) {
                        if ($item === null || $item->key === null) continue;
                        $key = literal($item->key);
                        $val = literal($item->value);
                        if ($key === 'prefix' && is_string($val)) $p = joinPath($p, $val);
                        if ($key === 'middleware') $mw = array_merge($mw, (array) $val);
                        if ($key === 'namespace' && is_string($val)) $ns = qualify($val, $ns);
                    }
                    $group = $args[1]->value;
                } else {
                    $group = $args[0]->value ?? null;
                }
            } elseif (in_array($name, ['apiResource', 'resource'], true) && is_string($first)) {
                $resource = [$first, $args, array_slice($chain, $i + 1), $name === 'apiResource'];
                break;
            } elseif (in_array(strtolower($name), HTTP_VERBS, true)) {
                $route = [strtoupper($name), (string) $first, $args[1]->value ?? null, $stmt->getStartLine()];
            }
        }

        if ($resource !== null) {
            [$rname, $rargs, $rest, $api] = $resource;
            array_push($routes, ...resourceRoutes($rname, $rargs, $rest, $api, $p, $mw, $stmt->getStartLine(), $file));
        } elseif ($group instanceof Expr\Closure) {
            walkRoutes($group->stmts, $p, $mw, $ctrl, $ns, $file, $routes);
        } elseif ($group instanceof Expr\ArrowFunction) {
            walkRoutes([new Node\Stmt\Expression($group->expr)], $p, $mw, $ctrl, $ns, $file, $routes);
        } elseif ($route !== null) {
            [$verb, $path, $handlerNode, $line] = $route;
            $routes[] = makeRoute($verb, joinPath($p, $path), resolveHandler($handlerNode, $ctrl, $ns), $mw, $line, $file);
        }
    }
}

/* ------------------------------------------------------------- code facts */

/** Classify a guard condition by what it talks about. */
function classifyCondition(string $code): array
{
    $kinds = [];
    $authUserId = '/(user\(\)|auth\(\)->user\(\)|Auth::user\(\))->id\b|Auth::id\(\)|auth\(\)->id\(\)/';
    if ((preg_match('/user_id/', $code) && preg_match('/user\(\)|auth\(\)|Auth::/', $code))
        || preg_match($authUserId, $code)) {
        $kinds[] = 'ownership';
    }
    if (preg_match('/->(status|state)\b/', $code)) $kinds[] = 'state';
    if (preg_match('/email_verified_at|hasVerifiedEmail/', $code)) $kinds[] = 'verification';
    if (preg_match('/isAdmin|hasRole|hasPermission|->role\b|->is_admin\b|can\(/', $code)) $kinds[] = 'role';
    return $kinds ?: ['other'];
}

/** The quoted values a state condition compares against: "$o->status !== 'paid'" -> ['paid']. */
function stateValues(string $code): array
{
    preg_match_all("/'([^']*)'/", $code, $m);
    return array_values(array_unique($m[1]));
}

/** Does this block reject the request (403/409/abort/throw/reject)? */
function rejects(string $code): bool
{
    return (bool) preg_match('/\babort\b|\bthrow\b|\breject\w*\(|\b4\d\d\b/', $code);
}

function makeGuard(array $kinds, string $code, int $line, string $source = 'code'): array
{
    $guard = ['kinds' => $kinds, 'code' => $code, 'line' => $line, 'source' => $source];
    if (in_array('state', $kinds, true)) $guard['states'] = stateValues($code);
    return $guard;
}

/** Analyse one controller method, closure, middleware handle() or FormRequest authorize(). */
function analyzeFunction(Node\FunctionLike $fn, string $file, array $lines, NodeFinder $finder, Printer $printer): array
{
    $start = $fn->getStartLine();
    $end = $fn->getEndLine();
    $facts = [
        'file'          => $file,
        'start_line'    => $start,
        'end_line'      => $end,
        'source'        => implode('', array_slice($lines, $start - 1, $end - $start + 1)),
        'bound_models'  => [],
        'form_requests' => [],
        'model_loads'   => [],
        'creates'       => [],
        'field_writes'  => [],
        'deletes'       => false,
        'mass_updates'  => false,
        'scoped_query'  => false,
        'guards'        => [],
    ];

    // Typed parameters: "Order $order" = route model binding; "ShipOrderRequest $request" = FormRequest
    foreach ($fn->getParams() as $param) {
        if (!$param->type instanceof Node\Name || !$param->var instanceof Expr\Variable) continue;
        $type = $param->type->getLast();
        if ($type === 'Request' || $type === 'Closure') continue;
        if (str_ends_with($type, 'Request')) {
            $facts['form_requests'][] = $type;
            continue;
        }
        $facts['bound_models'][] = ['param' => $param->var->name, 'model' => $type];
        $facts['model_loads'][] = ['model' => $type, 'by' => '$' . $param->var->name, 'via' => 'route-binding', 'line' => $param->getStartLine()];
    }

    foreach ($finder->findInstanceOf($fn, Expr\StaticCall::class) as $call) {
        if (!$call->class instanceof Node\Name || !$call->name instanceof Node\Identifier) continue;
        $cls = $call->class->getLast();
        $name = $call->name->toString();
        if (in_array($name, ['find', 'findOrFail'], true)) {
            $facts['model_loads'][] = ['model' => $cls, 'by' => isset($call->args[0]) ? $printer->prettyPrintExpr($call->args[0]->value) : null, 'via' => $name, 'line' => $call->getStartLine()];
        } elseif ($name === 'create') {
            $facts['creates'][] = $cls;
        } elseif ($cls === 'Gate' && in_array($name, ['authorize', 'allows', 'denies'], true)) {
            $facts['guards'][] = makeGuard(['policy'], $printer->prettyPrintExpr($call), $call->getStartLine());
        }
    }

    foreach ($finder->findInstanceOf($fn, Expr\MethodCall::class) as $call) {
        if (!$call->name instanceof Node\Identifier) continue;
        $name = $call->name->toString();
        if ($name === 'authorize' && $call->var instanceof Expr\Variable && $call->var->name === 'this') {
            $facts['guards'][] = makeGuard(['policy'], $printer->prettyPrintExpr($call), $call->getStartLine());
        } elseif ($name === 'delete') {
            $facts['deletes'] = true;
        } elseif ($name === 'update') {
            $facts['mass_updates'] = true;
        }
        // $request->user()->orders()  /  auth()->user()->posts()  => query scoped to the caller
        if ($call->var instanceof Expr\MethodCall && $call->var->name instanceof Node\Identifier && $call->var->name->toString() === 'user') {
            $facts['scoped_query'] = true;
        }
    }

    foreach ($finder->findInstanceOf($fn, Expr\Assign::class) as $assign) {
        if ($assign->var instanceof Expr\PropertyFetch && $assign->var->name instanceof Node\Identifier) {
            $facts['field_writes'][] = [
                'field' => $assign->var->name->toString(),
                'value' => literal($assign->expr),
                'line'  => $assign->getStartLine(),
            ];
        }
    }

    foreach ($finder->findInstanceOf($fn, Node\Stmt\If_::class) as $if) {
        if (!rejects($printer->prettyPrint($if->stmts))) continue;
        $cond = $printer->prettyPrintExpr($if->cond);
        $facts['guards'][] = makeGuard(classifyCondition($cond), $cond, $if->getStartLine());
    }

    foreach ($finder->findInstanceOf($fn, Expr\FuncCall::class) as $call) {
        if (!$call->name instanceof Node\Name) continue;
        $name = $call->name->toString();
        if (in_array($name, ['abort_if', 'abort_unless'], true) && isset($call->args[0])) {
            $cond = $printer->prettyPrintExpr($call->args[0]->value);
            $facts['guards'][] = makeGuard(classifyCondition($cond), "$name($cond)", $call->getStartLine());
        }
    }

    return $facts;
}

/** Index every class in a set of files: short class name -> [file, class node, lines]. */
function indexClasses(array $files, string $root, $parser, NodeFinder $finder, bool $byFullName = false): array
{
    $index = [];
    foreach ($files as $path) {
        try {
            $ast = parseResolved($parser, file_get_contents($path));
        } catch (PhpParser\Error $e) {
            continue;                               // skip files the parser cannot read
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\Class_::class) as $class) {
            if ($class->name === null) continue;
            $key = $byFullName && isset($class->namespacedName) ? $class->namespacedName->toString() : $class->name->toString();
            $index[$key] ??= ['file' => relPath($root, $path), 'class' => $class, 'lines' => file($path)];
        }
    }
    return $index;
}

/** Find a controller by full name; if not found, by short name (first match). */
function findController(array $byFull, ?string $fqcn, ?string $short): ?array
{
    if ($fqcn !== null && isset($byFull[$fqcn])) return $byFull[$fqcn];
    foreach ($byFull as $name => $info) {
        if ($short !== null && shortClass($name) === $short) return $info;
    }
    return null;
}

/* ------------------------------------------------------------- FormRequests */

/**
 * A FormRequest's authorize() runs before the controller. If it returns anything other than
 * a plain `true`, it is a guard; its return expression is classified like an if-condition.
 */
function formRequestGuards(array $requestClasses, NodeFinder $finder, Printer $printer): array
{
    $guards = [];
    foreach ($requestClasses as $name => $info) {
        $method = $info['class']->getMethod('authorize');
        if ($method === null) continue;
        foreach ($finder->findInstanceOf($method, Node\Stmt\Return_::class) as $ret) {
            if ($ret->expr === null) continue;
            if ($ret->expr instanceof Expr\ConstFetch && strtolower($ret->expr->name->toString()) === 'true') continue;
            $code = $printer->prettyPrintExpr($ret->expr);
            $kinds = classifyCondition($code);
            if ($kinds === ['other']) $kinds = ['policy'];
            $guards[$name][] = makeGuard($kinds, "$name::authorize(): $code", $ret->getStartLine(), 'form-request');
        }
    }
    return $guards;
}

/* --------------------------------------------------------------- middleware */

/**
 * Reads the middleware aliases from app/Http/Kernel.php ($routeMiddleware or $middlewareAliases)
 * and analyses each custom middleware's handle() method:
 *   always      - guard kinds the middleware always enforces ("authenticated" if it rejects at all)
 *   conditional - guard kinds enforced only when a route passes a given parameter,
 *                 e.g. handle($request, $next, $model, $mode) with if ($mode === 'owned') {...}
 */
function analyzeMiddleware(string $root, array $classIndex, $parser, NodeFinder $finder, Printer $printer): array
{
    $out = [];
    $kernel = "$root/app/Http/Kernel.php";
    if (!is_file($kernel)) return $out;
    $ast = $parser->parse(file_get_contents($kernel));
    foreach ($finder->findInstanceOf($ast, Node\Stmt\PropertyProperty::class) as $prop) {
        if (!in_array($prop->name->toString(), ['routeMiddleware', 'middlewareAliases'], true)) continue;
        if (!$prop->default instanceof Expr\Array_) continue;
        foreach ($prop->default->items as $item) {
            if ($item === null || $item->key === null) continue;
            $alias = literal($item->key);
            $class = literal($item->value);
            if (!is_string($alias) || !is_string($class)) continue;
            $entry = ['class' => $class, 'file' => null, 'always' => [], 'conditional' => []];
            if (isset($classIndex[$class]) && ($handle = $classIndex[$class]['class']->getMethod('handle'))) {
                $entry['file'] = $classIndex[$class]['file'];
                $entry = array_merge($entry, middlewareChecks($handle, $finder, $printer));
            }
            $out[$alias] = $entry;
        }
    }
    return $out;
}

function middlewareChecks(Node\Stmt\ClassMethod $handle, NodeFinder $finder, Printer $printer): array
{
    // Route parameters start after ($request, $next): handle($request, $next, $a, $b) -> $a = 0, $b = 1
    $paramIndex = [];
    foreach (array_slice($handle->params, 2) as $i => $param) {
        if ($param->var instanceof Expr\Variable) $paramIndex[$param->var->name] = $i;
    }

    $always = [];
    $conditional = [];
    foreach ($finder->findInstanceOf($handle, Node\Stmt\If_::class) as $if) {
        $cond = $if->cond;
        $body = $printer->prettyPrint($if->stmts);

        // if ($mode === 'owned') { ... }  -> conditional on route parameter
        $paramName = null;
        $value = null;
        if ($cond instanceof Expr\BinaryOp\Identical || $cond instanceof Expr\BinaryOp\Equal) {
            foreach ([[$cond->left, $cond->right], [$cond->right, $cond->left]] as [$a, $b]) {
                if ($a instanceof Expr\Variable && is_string($a->name) && isset($paramIndex[$a->name]) && $b instanceof Node\Scalar\String_) {
                    $paramName = $a->name;
                    $value = $b->value;
                }
            }
        }
        if ($paramName !== null) {
            $kinds = [];
            // the body narrows the lookup to the record named in the URL or to the user's own records
            if (preg_match("/where\(\s*'(id|user_id|owner_id)'\s*,\s*\\\$request->route\(/", $body)
                || preg_match('/user_id.*(user\(\)|auth\(\))/', $body)) {
                $kinds[] = 'ownership';
            }
            if (preg_match('/->(status|state)\b/', $body)) $kinds[] = 'state';
            if (preg_match('/isAdmin|hasRole|->role\b|->is_admin\b/', $body)) $kinds[] = 'role';
            if ($kinds) {
                $conditional[] = ['param' => $paramName, 'param_index' => $paramIndex[$paramName], 'equals' => $value, 'kinds' => $kinds];
            }
            continue;
        }

        if (rejects($body)) {
            $always[] = 'authenticated';
            foreach (classifyCondition($printer->prettyPrintExpr($cond)) as $k) {
                if ($k !== 'other') $always[] = $k;
            }
        }
    }
    return ['always' => array_values(array_unique($always)), 'conditional' => $conditional];
}

/* ------------------------------------------------------------ models/tables */

/** Tables from migrations: Schema::create('orders', function (Blueprint $table) { ... }) */
function tablesFromMigrations(string $root, $parser, NodeFinder $finder): array
{
    $tables = [];
    $files = glob("$root/database/migrations/*.php") ?: [];
    sort($files);                                   // migrations run in filename (date) order
    foreach ($files as $path) {
        $ast = $parser->parse(file_get_contents($path));
        foreach ($finder->findInstanceOf($ast, Expr\StaticCall::class) as $call) {
            if (!$call->class instanceof Node\Name || $call->class->getLast() !== 'Schema') continue;
            if (!$call->name instanceof Node\Identifier || $call->name->toString() !== 'create') continue;
            $table = literal($call->args[0]->value ?? null);
            $closure = $call->args[1]->value ?? null;
            if (!is_string($table) || !$closure instanceof Expr\Closure) continue;

            $t = newTable($table, 'migration:' . basename($path));
            foreach ($finder->findInstanceOf($closure->stmts, Expr\MethodCall::class) as $mc) {
                if (!$mc->name instanceof Node\Identifier) continue;
                $fn = $mc->name->toString();
                $col = literal($mc->args[0]->value ?? null);
                if ($fn === 'enum' && in_array($col, STATE_FIELDS, true)) {
                    $t['state_field'] = $col;
                    $t['states'] = (array) literal($mc->args[1]->value ?? null);
                }
                if ($fn === 'default' && $mc->var instanceof Expr\MethodCall && $mc->var->name instanceof Node\Identifier
                    && $mc->var->name->toString() === 'enum') {
                    $t['initial_state'] = literal($mc->args[0]->value ?? null);
                }
                if (in_array($fn, ['foreignId', 'unsignedBigInteger', 'bigInteger', 'integer', 'unsignedInteger'], true)
                    && in_array($col, OWNER_COLUMNS, true)) {
                    $t['owner_column'] = $col;
                }
                if ($fn === 'foreignIdFor' && $col === 'User') $t['owner_column'] = 'user_id';
                if ($col === 'password') $t['is_user_table'] = true;
            }
            $tables[$table] = $t;
        }
    }
    return $tables;
}

/** Tables from SQL dumps: CREATE TABLE `orders` ( `user_id` ..., `status` enum('a','b') DEFAULT 'a', ... ) */
function tablesFromSql(array $files): array
{
    $tables = [];
    foreach ($files as $path) {
        $sql = file_get_contents($path);
        preg_match_all('/CREATE TABLE\s+(?:IF NOT EXISTS\s+)?[`"]?(\w+)[`"]?\s*\((.*?)\)\s*(?:ENGINE|;)/is', $sql, $m, PREG_SET_ORDER);
        foreach ($m as [, $table, $body]) {
            $t = newTable($table, 'sql:' . basename($path));
            foreach (preg_split('/,\s*\n/', $body) as $line) {
                if (!preg_match('/^\s*[`"]?(\w+)[`"]?\s+(\w+)(.*)$/s', $line, $c)) continue;
                [, $col, $type, $rest] = $c;
                if (in_array(strtolower($col), STATE_FIELDS, true) && strtolower($type) === 'enum') {
                    preg_match('/\((.*?)\)/s', $rest, $vals);
                    preg_match_all("/'([^']*)'/", $vals[1] ?? '', $v);
                    $t['state_field'] = strtolower($col);
                    $t['states'] = $v[1];
                    if (preg_match("/DEFAULT\s+'([^']*)'/i", $rest, $d)) $t['initial_state'] = $d[1];
                }
                if (in_array(strtolower($col), OWNER_COLUMNS, true)) $t['owner_column'] = strtolower($col);
                if (strtolower($col) === 'password') $t['is_user_table'] = true;
            }
            $tables[$table] = $t;
        }
    }
    return $tables;
}

function newTable(string $table, string $source): array
{
    return ['table' => $table, 'state_field' => null, 'states' => [], 'initial_state' => null,
            'owner_column' => null, 'is_user_table' => false, 'schema_source' => $source];
}

/** Model classes: "class Order extends Model" (+ optional protected $table = '...'). */
function modelClasses(array $classIndex): array
{
    $models = [];
    foreach ($classIndex as $name => $info) {
        $class = $info['class'];
        $parent = $class->extends ? $class->extends->getLast() : null;
        if (!in_array($parent, ['Model', 'Authenticatable', 'Pivot', 'User'], true)) continue;
        $table = null;
        foreach ($class->getProperties() as $prop) {
            foreach ($prop->props as $p) {
                if ($p->name->toString() === 'table') $table = literal($p->default);
            }
        }
        $models[$name] = ['table' => is_string($table) ? $table : modelToTable($name),
                          'authenticatable' => $parent === 'Authenticatable', 'file' => $info['file']];
    }
    return $models;
}

/** Join model classes with table schemas. Tables without a class get a name from the table. */
function buildModels(array $classes, array $tables): array
{
    $models = [];
    $used = [];
    foreach ($classes as $name => $c) {
        $t = $tables[$c['table']] ?? newTable($c['table'], 'none');
        $used[$c['table']] = true;
        $models[$name] = finishModel($t, $c['authenticatable'], $c['file']);
    }
    foreach ($tables as $table => $t) {
        if (isset($used[$table])) continue;
        $models[tableToModel($table)] = finishModel($t, false, null);
    }
    return $models;
}

function finishModel(array $t, bool $authenticatable, ?string $file): array
{
    if ($t['states'] && $t['initial_state'] === null) $t['initial_state'] = $t['states'][0];
    $isUser = $t['is_user_table'] || $authenticatable;
    // A user record is "owned" by the user it describes (owner = its own id).
    $t['is_user_table'] = $isUser;
    $t['owner_column'] = $t['owner_column'] ?? ($isUser ? 'id' : null);
    $t['user_owned'] = $t['owner_column'] !== null;
    $t['model_file'] = $file;
    return $t;
}

/* --------------------------------------------------------------------- run */

// API route files: routes/api.php, or any routes/api*.php (e.g. api.base.php, api_v2.php)
$routeFiles = is_file("$root/routes/api.php") ? ["$root/routes/api.php"] : (glob("$root/routes/api*.php") ?: []);
if (!$routeFiles) {
    fwrite(STDERR, "no API route file (routes/api.php or routes/api*.php) found under $root\n");
    exit(1);
}
$routes = [];
$routeLines = [];
foreach ($routeFiles as $rf) {
    $rel = relPath($root, $rf);
    $routeLines[$rel] = file($rf);
    walkRoutes(parseResolved($parser, file_get_contents($rf)), '', [], null, null, $rel, $routes);
}

// Controllers can live anywhere under app/ (e.g. BookStack keeps them in app/Entities/Controllers)
$controllers = indexClasses(phpFiles("$root/app"), $root, $parser, $finder, true);
$requests    = indexClasses(phpFiles("$root/app/Http/Requests"), $root, $parser, $finder);
$middlewares = indexClasses(phpFiles("$root/app/Http/Middleware"), $root, $parser, $finder);
$modelFiles  = array_merge(phpFiles("$root/app/Models"), glob("$root/app/*.php") ?: []);
$modelIndex  = indexClasses($modelFiles, $root, $parser, $finder);

$requestGuards = formRequestGuards($requests, $finder, $printer);

$endpoints = [];
$skippedResourceRoutes = [];
foreach ($routes as $r) {
    $facts = null;
    if ($r['handler_kind'] === 'closure') {
        $facts = analyzeFunction($r['_closure'], $r['routes_file'], $routeLines[$r['routes_file']], $finder, $printer);
        $r['controller'] = null;
        $r['action'] = null;
        $key = 'closure@' . $r['routes_file'] . ':' . $r['routes_line'];
    } else {
        $key = "{$r['controller']}@{$r['action']}";
        $info = findController($controllers, $r['controller_fqcn'], $r['controller']);
        $method = $info ? $info['class']->getMethod((string) $r['action']) : null;
        if ($method !== null) {
            $facts = analyzeFunction($method, $info['file'], $info['lines'], $finder, $printer);
        } elseif ($info !== null && !empty($r['from_resource'])) {
            // Route::resource registers every standard action, but this controller doesn't define this one:
            // calling it would fail, so it is not a real endpoint.
            $skippedResourceRoutes[] = $r['id'];
            continue;
        }
    }
    if ($facts !== null) {
        foreach ($facts['form_requests'] as $req) {
            foreach ($requestGuards[$req] ?? [] as $g) $facts['guards'][] = $g;
        }
    }
    unset($r['_closure']);
    $endpoints[] = $r + ['handler' => $key, 'facts' => $facts];
}

$sqlFiles = array_merge(glob("$root/database/*.sql") ?: [], $extraSql);
$tables = tablesFromMigrations($root, $parser, $finder) + tablesFromSql($sqlFiles);
$models = buildModels(modelClasses($modelIndex), $tables);

$middleware = analyzeMiddleware($root, $middlewares, $parser, $finder, $printer);

echo json_encode(['app_root' => $root, 'endpoints' => $endpoints, 'models' => $models, 'middleware' => $middleware,
                  'skipped_resource_routes' => $skippedResourceRoutes],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
