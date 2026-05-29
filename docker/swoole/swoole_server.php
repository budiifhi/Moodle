<?php
use Swoole\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;

$server = new Server("0.0.0.0", 8080);
$web_root = dirname(dirname(__DIR__)) . '/public';

// Enable static file serving so Swoole can serve CSS, JS, images, etc.
$server->set([
    'document_root' => $web_root,
    'enable_static_handler' => true,
    'static_handler_locations' => ['/theme', '/pix', '/lib', '/pluginfile.php'],
]);

$server->on("start", function (Server $server) {
    echo "Swoole HTTP server is started at http://0.0.0.0:8080\n";
});

$server->on("request", function (Request $request, Response $response) {
    global $web_root;
    $uri = $request->server['request_uri'];
    
    // Default to index.php if requesting directory
    if ($uri === '/' || substr($uri, -1) === '/') {
        $uri .= 'index.php';
    }
    
    $script_file = $web_root . $uri;
    
    // Check if the requested PHP file exists
    if (!file_exists($script_file) || !is_file($script_file) || pathinfo($script_file, PATHINFO_EXTENSION) !== 'php') {
        $response->status(404);
        $response->end("File not found: " . htmlspecialchars($uri));
        return;
    }
    
    // 1. Reset and populate PHP Superglobals dynamically from Swoole Request
    $_GET = $request->get ?? [];
    $_POST = $request->post ?? [];
    $_COOKIE = $request->cookie ?? [];
    $_FILES = $request->files ?? [];
    
    $_SERVER = [];
    foreach ($request->server as $key => $value) {
        $_SERVER[strtoupper($key)] = $value;
    }
    foreach ($request->header as $key => $value) {
        $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $key))] = $value;
    }
    $_SERVER['REQUEST_URI'] = $uri;
    $_SERVER['SCRIPT_FILENAME'] = $script_file;
    $_SERVER['SCRIPT_NAME'] = $uri;
    $_SERVER['PHP_SELF'] = $uri;
    $_SERVER['DOCUMENT_ROOT'] = $web_root;
    
    // 2. Clear global state from previous requests to prevent memory leakage
    $whitelist = [
        'GLOBALS', '_GET', '_POST', '_COOKIE', '_FILES', '_SERVER', '_ENV',
        'server', 'request', 'response', 'web_root', 'script_file', 'uri'
    ];
    foreach ($GLOBALS as $key => $value) {
        if (!in_array($key, $whitelist)) {
            unset($GLOBALS[$key]);
        }
    }
    
    // 3. Execute the PHP script directly inside an output buffer
    ob_start();
    try {
        include $script_file;
    } catch (\Swoole\ExitException $e) {
        // Cleanly catch exit/die called by Moodle without crashing the Swoole worker
        $status = $e->getStatus();
    } catch (\Throwable $t) {
        // Catch exceptions and print detailed error logs
        echo "Error: " . $t->getMessage() . " in " . $t->getFile() . " on line " . $t->getLine() . "\n";
        echo $t->getTraceAsString() . "\n";
    }
    
    $output = ob_get_clean();
    
    // Parse and send standard headers set during script execution
    if (function_exists('headers_list')) {
        foreach (headers_list() as $header) {
            if (strpos($header, ':') !== false) {
                list($key, $value) = explode(':', $header, 2);
                $response->header(trim($key), trim($value));
            }
        }
    }
    
    $response->end($output);
});

$server->start();
