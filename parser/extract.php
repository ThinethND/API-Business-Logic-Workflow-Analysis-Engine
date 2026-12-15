<?php
/**
 * Stage 1 - Structural extraction (deterministic, no LLM).
 *
 * Usage: php extract.php <laravel_root>
 * Reads routes/api.php and app/Http/Controllers/**.php directly (the app is never booted)
 * and prints one JSON document describing every route and the facts found in its handler.
 */

require __DIR__ . '/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard as Printer;

const HTTP_VERBS = ['get', 'post', 'put', 'patch', 'delete'];

$root = rtrim($argv[1] ?? '', '/');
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
            $routes[] = [
                'id'           => "$verb $full",
                'method'       => $verb,
                'path'         => $full,
                'controller'   => is_array($handler) ? $handler[0] : null,
                'action'       => is_array($handler) ? $handler[1] : null,
                'middleware'   => array_values(array_unique($mw)),
                'has_id_param' => (bool) preg_match('/\{[^}]+\}/', $full),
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

/** Does this block reject the request (403/409/abort/throw)? */
function rejects(string $code): bool
{
    return (bool) preg_match('/\babort\b|\bthrow\b|\b4\d\d\b/', $code);
}

function analyzeMethod(Node\Stmt\ClassMethod $method, string $file, array $lines, NodeFinder $finder, Printer $printer): array
{
    $facts = [
        'file'         => $file,
        'start_line'   => $method->getStartLine(),
        'end_line'     => $method->getEndLine(),
        'source'       => implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1)),
        'model_loads'  => [],
        'creates'      => [],
        'field_writes' => [],
        'deletes'      => false,
        'mass_updates' => false,
        'scoped_query' => false,
        'guards'       => [],
    ];

    foreach ($finder->findInstanceOf($method, Expr\StaticCall::class) as $call) {
        if (!$call->class instanceof Node\Name || !$call->name instanceof Node\Identifier) continue;
        $cls = $call->class->getLast();
        $fn  = $call->name->toString();
        if (in_array($fn, ['find', 'findOrFail'], true)) {
            $facts['model_loads'][] = ['model' => $cls, 'by' => isset($call->args[0]) ? $printer->prettyPrintExpr($call->args[0]->value) : null, 'line' => $call->getStartLine()];
        } elseif ($fn === 'create') {
            $facts['creates'][] = $cls;
        } elseif ($cls === 'Gate' && in_array($fn, ['authorize', 'allows', 'denies'], true)) {
            $facts['guards'][] = ['kinds' => ['policy'], 'code' => $printer->prettyPrintExpr($call), 'line' => $call->getStartLine()];
        }
    }

    foreach ($finder->findInstanceOf($method, Expr\MethodCall::class) as $call) {
        if (!$call->name instanceof Node\Identifier) continue;
        $fn = $call->name->toString();
        if ($fn === 'authorize' && $call->var instanceof Expr\Variable && $call->var->name === 'this') {
            $facts['guards'][] = ['kinds' => ['policy'], 'code' => $printer->prettyPrintExpr($call), 'line' => $call->getStartLine()];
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
        $facts['guards'][] = ['kinds' => classifyCondition($cond), 'code' => $cond, 'line' => $if->getStartLine()];
    }

    foreach ($finder->findInstanceOf($method, Expr\FuncCall::class) as $call) {
        if (!$call->name instanceof Node\Name) continue;
        $fn = $call->name->toString();
        if (in_array($fn, ['abort_if', 'abort_unless'], true) && isset($call->args[0])) {
            $cond = $printer->prettyPrintExpr($call->args[0]->value);
            $facts['guards'][] = ['kinds' => classifyCondition($cond), 'code' => "$fn($cond)", 'line' => $call->getStartLine()];
        }
    }

    return $facts;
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
        $relative = ltrim(substr($f->getPathname(), strlen($root)), '/');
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

echo json_encode(['app_root' => $root, 'endpoints' => $endpoints], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
