<?php
/**
 * Stage 1 - Structural extraction (deterministic, no LLM).
 *
 * Usage: php extract.php <laravel_root>
 * Reads routes/api.php, app/Http/Controllers/**.php and database/migrations/*.php directly
 * (the app is never booted) and prints one JSON document:
 *   - endpoints: every route plus the facts found in its handler method
 *   - models:    every table found in migrations (state values, whether it belongs to a user)
 */

require __DIR__ . '/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard as Printer;

const HTTP_VERBS = ['get', 'post', 'put', 'patch', 'delete'];
const STATE_FIELDS = ['status', 'state'];
const OWNER_COLUMNS = ['user_id', 'owner_id', 'customer_id'];

$root = rtrim($argv[1] ?? '', '/\\');
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "usage: php extract.php <laravel_root>\n");
    exit(1);
}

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

/** "orders" -> "Order", "categories" -> "Category", "order_items" -> "OrderItem" (simple English rules). */
function tableToModel(string $table): string
{
    if (str_ends_with($table, 'ies')) {
        $singular = substr($table, 0, -3) . 'y';
    } elseif (str_ends_with($table, 'ses')) {
        $singular = substr($table, 0, -2);
    } elseif (str_ends_with($table, 's')) {
        $singular = substr($table, 0, -1);
    } else {
        $singular = $table;
    }
    return str_replace(' ', '', ucwords(str_replace('_', ' ', $singular)));
}

/* ------------------------------------------------------------------ routes */

function walkRoutes(array $stmts, string $prefix, array $middleware, array &$routes): void
{
    foreach ($stmts as $stmt) {
        if (!$stmt instanceof Node\Stmt\Expression) continue;
        $chain = flattenRouteChain($stmt->expr);
        if ($chain === null) continue;

        $p = $prefix;
        $mw = $middleware;
        $group = null;
        $route = null;

        foreach ($chain as [$name, $args]) {
            $first = isset($args[0]) ? literal($args[0]->value) : null;
            if ($name === 'prefix') {
                $p = joinPath($prefix, (string) $first);
            } elseif ($name === 'middleware') {
                $mw = array_merge($mw, (array) $first);
            } elseif ($name === 'group') {
                $group = $args[0]->value ?? null;
            } elseif (in_array(strtolower($name), HTTP_VERBS, true)) {
                $handler = isset($args[1]) ? literal($args[1]->value) : null;
                $route = [strtoupper($name), (string) $first, $handler, $stmt->getStartLine()];
            }
        }

        if ($group instanceof Expr\Closure) {
            walkRoutes($group->stmts, $p, $mw, $routes);
        } elseif ($route !== null) {
            [$verb, $path, $handler, $line] = $route;
            $full = joinPath($p, $path);
            preg_match_all('/\{(\w+)\??\}/', $full, $m);
            $routes[] = [
                'id'           => "$verb $full",
                'method'       => $verb,
                'path'         => $full,
                'path_params'  => $m[1],
                'controller'   => is_array($handler) ? $handler[0] : null,
                'action'       => is_array($handler) ? $handler[1] : null,
                'middleware'   => array_values(array_unique($mw)),
                'has_id_param' => count($m[1]) > 0,
                'routes_line'  => $line,
            ];
        }
    }
}

/* ------------------------------------------------------------- controllers */

/** Classify a guard condition by what it talks about. */
function classifyCondition(string $code): array
{
    $kinds = [];
    if (preg_match('/user_id/', $code) && preg_match('/user\(\)|auth\(\)|Auth::/', $code)) $kinds[] = 'ownership';
    if (preg_match('/->(status|state)\b/', $code)) $kinds[] = 'state';
    if (preg_match('/email_verified_at|hasVerifiedEmail/', $code)) $kinds[] = 'verification';
    if (preg_match('/isAdmin|hasRole|->role\b/', $code)) $kinds[] = 'role';
    return $kinds ?: ['other'];
}

/** The quoted values a state condition compares against: "$o->status !== 'paid'" -> ['paid']. */
function stateValues(string $code): array
{
    preg_match_all("/'([^']*)'/", $code, $m);
    return array_values(array_unique($m[1]));
}

/** Does this block reject the request (403/409/abort/throw)? */
function rejects(string $code): bool
{
    return (bool) preg_match('/\babort\b|\bthrow\b|\b4\d\d\b/', $code);
}

function makeGuard(array $kinds, string $code, int $line): array
{
    $guard = ['kinds' => $kinds, 'code' => $code, 'line' => $line];
    if (in_array('state', $kinds, true)) $guard['states'] = stateValues($code);
    return $guard;
}

function analyzeMethod(Node\Stmt\ClassMethod $method, string $file, array $lines, NodeFinder $finder, Printer $printer): array
{
    $facts = [
        'file'           => $file,
        'start_line'     => $method->getStartLine(),
        'end_line'       => $method->getEndLine(),
        'source'         => implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1)),
        'bound_models'   => [],
        'model_loads'    => [],
        'creates'        => [],
        'field_writes'   => [],
        'deletes'        => false,
        'mass_updates'   => false,
        'scoped_query'   => false,
        'guards'         => [],
    ];

    // Route model binding: "public function ship(Order $order)" -> Laravel loads the Order for us.
    foreach ($method->params as $param) {
        if (!$param->type instanceof Node\Name || !$param->var instanceof Expr\Variable) continue;
        $type = $param->type->getLast();
        if (str_ends_with($type, 'Request')) continue;       // Request / FormRequest, not a model
        $facts['bound_models'][] = ['param' => $param->var->name, 'model' => $type];
        $facts['model_loads'][] = ['model' => $type, 'by' => '$' . $param->var->name, 'via' => 'route-binding', 'line' => $param->getStartLine()];
    }

    foreach ($finder->findInstanceOf($method, Expr\StaticCall::class) as $call) {
        if (!$call->class instanceof Node\Name || !$call->name instanceof Node\Identifier) continue;
        $cls = $call->class->getLast();
        $fn  = $call->name->toString();
        if (in_array($fn, ['find', 'findOrFail'], true)) {
            $facts['model_loads'][] = ['model' => $cls, 'by' => isset($call->args[0]) ? $printer->prettyPrintExpr($call->args[0]->value) : null, 'via' => $fn, 'line' => $call->getStartLine()];
        } elseif ($fn === 'create') {
            $facts['creates'][] = $cls;
        } elseif ($cls === 'Gate' && in_array($fn, ['authorize', 'allows', 'denies'], true)) {
            $facts['guards'][] = makeGuard(['policy'], $printer->prettyPrintExpr($call), $call->getStartLine());
        }
    }

    foreach ($finder->findInstanceOf($method, Expr\MethodCall::class) as $call) {
        if (!$call->name instanceof Node\Identifier) continue;
        $fn = $call->name->toString();
        if ($fn === 'authorize' && $call->var instanceof Expr\Variable && $call->var->name === 'this') {
            $facts['guards'][] = makeGuard(['policy'], $printer->prettyPrintExpr($call), $call->getStartLine());
        } elseif ($fn === 'delete') {
            $facts['deletes'] = true;
        } elseif ($fn === 'update') {
            $facts['mass_updates'] = true;
        }
        // $request->user()->orders()  /  auth()->user()->posts()  => query scoped to the caller
        if ($call->var instanceof Expr\MethodCall && $call->var->name instanceof Node\Identifier && $call->var->name->toString() === 'user') {
            $facts['scoped_query'] = true;
        }
    }

    foreach ($finder->findInstanceOf($method, Expr\Assign::class) as $assign) {
        if ($assign->var instanceof Expr\PropertyFetch && $assign->var->name instanceof Node\Identifier) {
            $facts['field_writes'][] = [
                'field' => $assign->var->name->toString(),
                'value' => literal($assign->expr),
                'line'  => $assign->getStartLine(),
            ];
        }
    }

    foreach ($finder->findInstanceOf($method, Node\Stmt\If_::class) as $if) {
        $body = $printer->prettyPrint($if->stmts);
        if (!rejects($body)) continue;
        $cond = $printer->prettyPrintExpr($if->cond);
        $facts['guards'][] = makeGuard(classifyCondition($cond), $cond, $if->getStartLine());
    }

    foreach ($finder->findInstanceOf($method, Expr\FuncCall::class) as $call) {
        if (!$call->name instanceof Node\Name) continue;
        $fn = $call->name->toString();
        if (in_array($fn, ['abort_if', 'abort_unless'], true) && isset($call->args[0])) {
            $cond = $printer->prettyPrintExpr($call->args[0]->value);
            $facts['guards'][] = makeGuard(classifyCondition($cond), "$fn($cond)", $call->getStartLine());
        }
    }

    return $facts;
}

/* -------------------------------------------------------------- migrations */

/**
 * Reads Schema::create('orders', function (Blueprint $table) { ... }) blocks.
 * Records the state column's allowed values (in the order written), its default,
 * and whether the table has a user_id-style owner column.
 */
function analyzeMigrations(string $root, $parser, NodeFinder $finder): array
{
    $models = [];
    $dir = "$root/database/migrations";
    if (!is_dir($dir)) return $models;

    $files = glob("$dir/*.php");
    sort($files);                                   // migrations run in filename (date) order
    foreach ($files as $path) {
        $ast = $parser->parse(file_get_contents($path));
        foreach ($finder->findInstanceOf($ast, Expr\StaticCall::class) as $call) {
            if (!$call->class instanceof Node\Name || $call->class->getLast() !== 'Schema') continue;
            if (!$call->name instanceof Node\Identifier || $call->name->toString() !== 'create') continue;
            $table = literal($call->args[0]->value ?? null);
            $closure = $call->args[1]->value ?? null;
            if (!is_string($table) || !$closure instanceof Expr\Closure) continue;

            $model = [
                'table'        => $table,
                'state_field'  => null,
                'states'       => [],
                'initial_state'=> null,
                'owner_column' => null,
                'user_owned'   => false,
                'migration'    => basename($path),
            ];

            foreach ($finder->findInstanceOf($closure->stmts, Expr\MethodCall::class) as $mc) {
                if (!$mc->name instanceof Node\Identifier) continue;
                $fn = $mc->name->toString();
                $col = literal($mc->args[0]->value ?? null);

                // $table->enum('status', ['pending', 'paid', ...])
                if ($fn === 'enum' && in_array($col, STATE_FIELDS, true)) {
                    $model['state_field'] = $col;
                    $model['states'] = (array) literal($mc->args[1]->value ?? null);
                }
                // ...->default('pending') chained onto the enum
                if ($fn === 'default' && $mc->var instanceof Expr\MethodCall && $mc->var->name instanceof Node\Identifier
                    && $mc->var->name->toString() === 'enum') {
                    $model['initial_state'] = literal($mc->args[0]->value ?? null);
                }
                // $table->foreignId('user_id') / unsignedBigInteger('user_id') / foreignIdFor(User::class)
                if (in_array($fn, ['foreignId', 'unsignedBigInteger', 'bigInteger', 'integer'], true)
                    && in_array($col, OWNER_COLUMNS, true)) {
                    $model['owner_column'] = $col;
                    $model['user_owned'] = true;
                }
                if ($fn === 'foreignIdFor' && $col === 'User') {
                    $model['owner_column'] = 'user_id';
                    $model['user_owned'] = true;
                }
            }
            if ($model['states'] && $model['initial_state'] === null) {
                $model['initial_state'] = $model['states'][0];
            }
            $models[tableToModel($table)] = $model;
        }
    }
    return $models;
}

/* --------------------------------------------------------------------- run */

$routesFile = "$root/routes/api.php";
if (!is_file($routesFile)) {
    fwrite(STDERR, "routes/api.php not found under $root\n");
    exit(1);
}
$routes = [];
walkRoutes($parser->parse(file_get_contents($routesFile)), '', [], $routes);

$methods = [];
$ctrlDir = "$root/app/Http/Controllers";
if (is_dir($ctrlDir)) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ctrlDir));
    foreach ($it as $f) {
        if (!$f->isFile() || $f->getExtension() !== 'php') continue;
        $code = file_get_contents($f->getPathname());
        $lines = file($f->getPathname());
        $relative = str_replace('\\', '/', ltrim(substr($f->getPathname(), strlen($root)), '/\\'));
        foreach ($finder->findInstanceOf($parser->parse($code), Node\Stmt\Class_::class) as $class) {
            if ($class->name === null) continue;
            foreach ($class->getMethods() as $m) {
                if (!$m->isPublic()) continue;
                $methods[$class->name->toString() . '@' . $m->name->toString()] = analyzeMethod($m, $relative, $lines, $finder, $printer);
            }
        }
    }
}

$endpoints = [];
foreach ($routes as $r) {
    $key = "{$r['controller']}@{$r['action']}";
    $endpoints[] = $r + ['handler' => $key, 'facts' => $methods[$key] ?? null];
}

$models = analyzeMigrations($root, $parser, $finder);

echo json_encode(['app_root' => $root, 'endpoints' => $endpoints, 'models' => $models], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
