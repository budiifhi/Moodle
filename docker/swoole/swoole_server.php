<?php
use Swoole\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;

Swoole\Runtime::enableCoroutine(true);

define('SWOOLE_SERVER', true);

class SwoolePhpStreamWrapper {
    public $context;
    private $data;
    private $position = 0;
    private $fp;

    public function stream_open($path, $mode, $options, &$opened_path) {
        if ($path === 'php://input') {
            global $current_request_raw_content;
            $this->data = $current_request_raw_content ?? '';
            $this->position = 0;
            $this->fp = null;
            return true;
        }
        
        // Temporarily restore built-in wrapper to open native stream
        @stream_wrapper_restore('php');
        $this->fp = @fopen($path, $mode);
        @stream_wrapper_unregister('php');
        @stream_wrapper_register('php', self::class);
        return $this->fp !== false;
    }

    public function stream_read($count) {
        if ($this->fp) {
            return fread($this->fp, $count);
        }
        $ret = substr($this->data, $this->position, $count);
        $this->position += strlen($ret);
        return $ret;
    }

    public function stream_write($data) {
        if ($this->fp) {
            return fwrite($this->fp, $data);
        }
        return 0;
    }

    public function stream_eof() {
        if ($this->fp) {
            return feof($this->fp);
        }
        return $this->position >= strlen($this->data);
    }

    public function stream_tell() {
        if ($this->fp) {
            return ftell($this->fp);
        }
        return $this->position;
    }

    public function stream_seek($offset, $whence = SEEK_SET) {
        if ($this->fp) {
            return fseek($this->fp, $offset, $whence) === 0;
        }
        switch ($whence) {
            case SEEK_SET:
                $this->position = $offset;
                return true;
            case SEEK_CUR:
                $this->position += $offset;
                return true;
            case SEEK_END:
                $this->position = strlen($this->data) + $offset;
                return true;
        }
        return false;
    }

    public function stream_flush() {
        if ($this->fp) {
            return fflush($this->fp);
        }
        return true;
    }

    public function stream_close() {
        if ($this->fp) {
            fclose($this->fp);
        }
    }

    public function stream_stat() {
        if ($this->fp) {
            return fstat($this->fp);
        }
        return [];
    }
}

@stream_wrapper_unregister('php');
@stream_wrapper_register('php', SwoolePhpStreamWrapper::class);

$server = new Server("0.0.0.0", 8080);
$web_root = dirname(dirname(__DIR__)) . '/public';

$server->set([
    'document_root' => $web_root,
    'max_request' => 1000,
    'enable_coroutine' => true,
    'worker_num' => 32, // Match the 32 real CPU cores of the host
    'backlog' => 512, // Increase connection backlog queue size
    'buffer_output_size' => 32 * 1024 * 1024, // 32MB socket output buffer size to handle large assets without resets
    'max_wait_time' => 15, // Allow ample time for socket flushing on exit
]);

$server->on("start", function (Server $server) {
    // Start event
});

$server->on("request", function (Request $swoole_request, Response $swoole_response) {
    global $web_root;
    $uri = $swoole_request->server['request_uri'];
    

    // Default to index.php if requesting directory
    if ($uri === '/' || substr($uri, -1) === '/') {
        $uri .= 'index.php';
    }
    
    $script_file = '';
    $path_info = '';
    $script_name = $uri;
    
    // Check if the exact file exists on disk
    if (file_exists($web_root . $uri) && is_file($web_root . $uri)) {
        $script_file = $web_root . $uri;
    } else {
        // Check for PATH_INFO (e.g. /theme/styles.php/boost/123/all)
        $pos = strpos($uri, '.php/');
        if ($pos !== false) {
            $script_path = substr($uri, 0, $pos + 4);
            $path_info = substr($uri, $pos + 4);
            if (file_exists($web_root . $script_path) && is_file($web_root . $script_path)) {
                $script_file = $web_root . $script_path;
                $script_name = $script_path;
            }
        }
    }
    
    // Check if it's a dynamic route (e.g. starting with /esm/ or /api/)
    if (!$script_file) {
        $clean_path = parse_url($uri, PHP_URL_PATH);
        if (strpos($clean_path, '/esm/') === 0 || strpos($clean_path, '/api/') === 0) {
            $script_file = $web_root . '/r.php';
            $script_name = '/r.php';
            $path_info = $uri;
        }
    }
    
    if (!$script_file) {
        $swoole_response->status(404);
        $swoole_response->end("File not found: " . htmlspecialchars($uri));
        return;
    }
    
    // If it's a static file, serve it directly
    if (pathinfo($script_file, PATHINFO_EXTENSION) !== 'php') {
        $ext = strtolower(pathinfo($script_file, PATHINFO_EXTENSION));
        $mimes = [
            'css'   => 'text/css',
            'js'    => 'application/javascript',
            'png'   => 'image/png',
            'jpg'   => 'image/jpeg',
            'jpeg'  => 'image/jpeg',
            'gif'   => 'image/gif',
            'svg'   => 'image/svg+xml',
            'ico'   => 'image/x-icon',
            'woff'  => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf'   => 'font/ttf',
            'json'  => 'application/json',
            'xml'   => 'application/xml',
        ];
        $mime_type = $mimes[$ext] ?? 'application/octet-stream';
        $swoole_response->header('Content-Type', $mime_type);
        $swoole_response->sendfile($script_file);
        return;
    }
    
    // 1. Reset and populate PHP Superglobals dynamically from Swoole Request
    $_GET = $swoole_request->get ?? [];
    $_POST = $swoole_request->post ?? [];
    $_COOKIE = $swoole_request->cookie ?? [];
    fwrite(STDERR, "DEBUG REQUEST COOKIES: " . json_encode($_COOKIE) . "\n");
    $_FILES = $swoole_request->files ?? [];
    
    $_SERVER = [];
    foreach ($swoole_request->server as $key => $value) {
        $_SERVER[strtoupper($key)] = $value;
    }
    foreach ($swoole_request->header as $key => $value) {
        $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $key))] = $value;
    }
    // Reconstruct the full original REQUEST_URI including the query string (required by Moodle's yui_combo.php)
    $uri_with_query = $uri;
    if (!empty($swoole_request->server['query_string'])) {
        $uri_with_query .= '?' . $swoole_request->server['query_string'];
    }
    $_SERVER['REQUEST_URI'] = $uri_with_query;
    $_SERVER['SCRIPT_FILENAME'] = $script_file;
    $_SERVER['SCRIPT_NAME'] = $script_name;
    $_SERVER['PATH_INFO'] = $path_info;
    $_SERVER['PHP_SELF'] = $uri;
    $_SERVER['DOCUMENT_ROOT'] = $web_root;
    
    global $current_request_raw_content;
    $current_request_raw_content = $swoole_request->rawContent();
    
    // 2. Clear dirty global states from previous requests to prevent memory leakage
    // Preserving core Moodle boots ($CFG, $DB, $SITE, $COURSE) in persistent RAM
    $whitelist = [
        'GLOBALS', '_GET', '_POST', '_COOKIE', '_FILES', '_SERVER', '_ENV',
        'server', 'swoole_request', 'swoole_response', 'web_root', 'script_file', 'uri', 'path_info', 'script_name',
        'CFG', 'DB', 'SITE', 'COURSE', 'YUI_config', 'M', 'SESSION', 'USER', 'current_request_raw_content', 'ACCESSLIB_PRIVATE',
        'PAGE', 'OUTPUT', 'ME', 'FULLME', 'SCRIPT', 'FULLSCRIPT'
    ];
    foreach (array_keys($GLOBALS) as $key) {
        if (!in_array($key, $whitelist)) {
            unset($GLOBALS[$key]);
        }
    }

    // 3. Persistent Request Booster: Re-initialize request-specific states on subsequent requests
    $is_booted = isset($GLOBALS['CFG']) && isset($GLOBALS['CFG']->version);
    $is_minimal_request = (strpos($uri, 'yui_combo.php') !== false || strpos($uri, 'styles.php') !== false || strpos($uri, 'javascript.php') !== false || strpos($uri, 'image.php') !== false || strpos($uri, 'font.php') !== false);
    
    if ($is_booted) {
        // If it's a minimal request but Moodle is already fully booted, ensure minimal functions are loaded
        if ($is_minimal_request) {
            global $CFG;
            if (!function_exists('min_clean_param')) {
                require_once($CFG->dirroot . '/lib/configonlylib.php');
            }
        } else {
            // Upgrade the worker from a "minimal boot" state to a "full boot" state if functions are missing
            if (!function_exists('redirect_if_major_upgrade_required')) {
                global $CFG, $OUTPUT;
                require_once($CFG->libdir .'/setuplib.php');
                require_once($CFG->libdir .'/filterlib.php');
                require_once($CFG->libdir .'/weblib.php');
                require_once($CFG->libdir .'/outputlib.php');
                require_once($CFG->libdir .'/dmllib.php');
                require_once($CFG->libdir .'/datalib.php');
                require_once($CFG->libdir .'/accesslib.php');
                require_once($CFG->libdir .'/deprecatedlib.php');
                require_once($CFG->libdir .'/moodlelib.php');
                require_once($CFG->libdir .'/enrollib.php');
                require_once($CFG->libdir .'/pagelib.php');
                require_once($CFG->libdir .'/blocklib.php');
                require_once($CFG->libdir .'/grouplib.php');
                require_once($CFG->libdir .'/sessionlib.php');
                require_once($CFG->libdir .'/editorlib.php');
                require_once($CFG->libdir .'/messagelib.php');
                require_once($CFG->libdir .'/modinfolib.php');
                
                raise_memory_limit(MEMORY_STANDARD);
                init_performance_info();
                $OUTPUT = new bootstrap_renderer();
                
                set_exception_handler('default_exception_handler');
                set_error_handler('default_error_handler', E_ALL);
            }
        }
        
        // Reset Moodle's permission library request-specific caches
        global $ACCESSLIB_PRIVATE;
        if (isset($ACCESSLIB_PRIVATE) && is_object($ACCESSLIB_PRIVATE)) {
            $ACCESSLIB_PRIVATE->dirtycontexts = null;
            $ACCESSLIB_PRIVATE->dirtyusers = null;
            $ACCESSLIB_PRIVATE->accessdatabyuser = array();
        }

        // Re-open or verify database connection is active and healthy
        global $DB;
        $db_ok = false;
        if (!empty($DB) && $DB instanceof \moodle_database) {
            try {
                $is_disposed = false;
                $ref = new \ReflectionClass($DB);
                if ($ref->hasProperty('disposed')) {
                    $prop = $ref->getProperty('disposed');
                    $prop->setAccessible(true);
                    $is_disposed = (bool)$prop->getValue($DB);
                }
                if (!$is_disposed) {
                    $db_ok = true;
                }
            } catch (\Throwable $ex) {
                $db_ok = false;
            }
        }
        
        if (!$db_ok) {
            unset($GLOBALS['DB']);
            try {
                setup_DB();
                $DB = $GLOBALS['DB'];
            } catch (\Throwable $db_err) {
                fwrite(STDERR, "Database Reconnect Error: " . $db_err->getMessage() . "\n");
            }
        }
        
        // Reset Moodle's request-specific page, output, and performance states
        global $PAGE, $OUTPUT, $SITE, $COURSE, $PERF;
        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        if (!empty($SITE)) {
            $COURSE = clone $SITE;
        }
        
        $PERF = new \stdClass();
        $PERF->sessionlock = [];
        $PERF->sessionlock['start'] = microtime(true);
        
        // Re-initialize current request URL variables
        if (function_exists('initialise_fullme')) {
            initialise_fullme();
        }
        
        // Reset PHP session state and prepare cookies for this request
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_name('MoodleSession');
        
        $sess_id_to_use = '';
        foreach ($_COOKIE as $key => $val) {
            if (strpos($key, 'MoodleSession') === 0 || $key === 'PHPSESSID') {
                session_name($key);
                $sess_id_to_use = $val;
                break;
            }
        }
        if (empty($sess_id_to_use)) {
            $sess_id_to_use = bin2hex(random_bytes(16));
        }
        session_id($sess_id_to_use);
        
        // Restart session fresh for the new user session cookie
        try {
            // Reset the static sessionactive property to null to bypass isset() early exit check
            $ref_sess = new \ReflectionClass('\core\session\manager');
            if ($ref_sess->hasProperty('sessionactive')) {
                $prop_sess = $ref_sess->getProperty('sessionactive');
                $prop_sess->setAccessible(true);
                $prop_sess->setValue(null, null);
            }
            \core\session\manager::init_empty_session();
            \core\session\manager::start();
        } catch (\Throwable $sess_err) {
            fwrite(STDERR, "Session Restart Error: " . $sess_err->getMessage() . "\n");
        }
    } else {
        // First boot initialization
        session_name('MoodleSession');
        session_save_path('/sec/root/moodledata/sessions');
        $sess_id_to_use = '';
        foreach ($_COOKIE as $key => $val) {
            if (strpos($key, 'MoodleSession') === 0 || $key === 'PHPSESSID') {
                session_name($key);
                $sess_id_to_use = $val;
                break;
            }
        }
        if (empty($sess_id_to_use)) {
            $sess_id_to_use = bin2hex(random_bytes(16));
        }
        session_id($sess_id_to_use);
    }
    
    // 3. Execute the PHP script directly inside an output buffer (non-removable to prevent Moodle ob_end_clean discarding it)
    $captured_output = '';
    ob_start(function($buffer) use (&$captured_output) {
        $captured_output .= $buffer;
        return '';
    }, 0, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE | PHP_OUTPUT_HANDLER_REMOVABLE);
    // Expose Moodle globals into the local scope of the included script
    global $CFG, $DB, $SESSION, $USER, $PAGE, $OUTPUT, $SITE, $COURSE, $ME, $FULLME, $SCRIPT;
    // Pre-populate raw HTTP request content variables to intercept php://input reads natively
    $raw_content = $swoole_request->rawContent();
    fwrite(STDERR, "Request Method: " . ($_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN') . ", Raw Content Length: " . strlen($raw_content) . ", Raw Content: " . substr($raw_content, 0, 100) . "\n");
    $arguments = $raw_content;
    $rawbody = $raw_content;
    $rawpostdata = $raw_content;
    $str = $raw_content;
    $body = $raw_content;
    $soaprequest = $raw_content;
    $inputstream = $raw_content;
    $postdata = $raw_content;
    $jsonstr = $raw_content;
    $old_cwd = getcwd();
    chdir(dirname($script_file));
    try {
        fwrite(STDERR, "DEBUG BEFORE INCLUDE: [is_booted=" . ($is_booted ? 'true' : 'false') . ", is_minimal=" . ($is_minimal_request ? 'true' : 'false') . "] \$PAGE is " . (isset($PAGE) ? (is_object($PAGE) ? get_class($PAGE) : gettype($PAGE)) : 'NOT_SET') . ", \$GLOBALS['PAGE'] is " . (isset($GLOBALS['PAGE']) ? (is_object($GLOBALS['PAGE']) ? get_class($GLOBALS['PAGE']) : gettype($GLOBALS['PAGE'])) : 'NOT_SET') . "\n");
        fwrite(STDERR, "DEBUG BEFORE INCLUDE: [is_booted=" . ($is_booted ? 'true' : 'false') . ", is_minimal=" . ($is_minimal_request ? 'true' : 'false') . "] \$DB is " . (isset($DB) ? (is_object($DB) ? get_class($DB) : gettype($DB)) : 'NOT_SET') . ", \$GLOBALS['DB'] is " . (isset($GLOBALS['DB']) ? (is_object($GLOBALS['DB']) ? get_class($GLOBALS['DB']) : gettype($GLOBALS['DB'])) : 'NOT_SET') . "\n");
        include $script_file;
    } catch (\Swoole\ExitException $e) {
        // Cleanly catch exit/die called by Moodle without crashing the Swoole worker
        $status = $e->getStatus();
        fwrite(STDERR, "Caught Swoole ExitException with status: " . $status . "\n");
    } catch (\Throwable $t) {
        // Catch exceptions and print detailed error logs to STDERR
        fwrite(STDERR, "Caught Throwable: " . $t->getMessage() . " in " . $t->getFile() . " on line " . $t->getLine() . "\n");
        fwrite(STDERR, $t->getTraceAsString() . "\n");
    } finally {
        try {
            chdir($old_cwd);
            // Run Moodle's shutdown handler to close sessions, transactions, and execute cleanup callbacks
            if (class_exists('\core\shutdown_manager') && \core\shutdown_manager::is_initialized()) {
                try {
                    \core\shutdown_manager::shutdown_handler();
                    // Clear the callbacks to prevent double-execution when SAPI process exits
                    $ref = new \ReflectionClass('\core\shutdown_manager');
                    $prop = $ref->getProperty('callbacks');
                    $prop->setAccessible(true);
                    $prop->setValue(null, []);
                } catch (\Throwable $sh_ex) {
                    fwrite(STDERR, "Shutdown Handler Error: " . $sh_ex->getMessage() . "\n");
                }
            }
            // Clean database state (roll back any active transaction to prevent transaction pollution)
            global $DB;
            if (isset($DB) && $DB instanceof \moodle_database) {
                try {
                    $is_disposed = false;
                    $ref = new \ReflectionClass($DB);
                    if ($ref->hasProperty('disposed')) {
                        $prop = $ref->getProperty('disposed');
                        $prop->setAccessible(true);
                        $is_disposed = (bool)$prop->getValue($DB);
                    }
                    if (!$is_disposed && $DB->is_transaction_started()) {
                        $DB->force_transaction_rollback();
                    }
                } catch (\Throwable $trans_ex) {
                    fwrite(STDERR, "Transaction Rollback Error: " . $trans_ex->getMessage() . "\n");
                }
            }
        } catch (\Throwable $fin_err) {
            fwrite(STDERR, "Finally Block Error: " . $fin_err->getMessage() . "\n");
        }
    }
    
    // Clear and close all output buffers to trigger our callback
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    $output = $captured_output;
    
    // Parse and send standard headers set during script execution
    if (function_exists('headers_list')) {
        foreach (headers_list() as $header) {
            if (strpos($header, ':') !== false) {
                list($key, $value) = explode(':', $header, 2);
                $swoole_response->header(trim($key), trim($value));
            }
        }
    }
    
    // Explicit Content-Type forcing for Moodle dynamic assets under Swoole/CLI
    $ext = '';
    if (!empty($path_info)) {
        $ext = strtolower(pathinfo($path_info, PATHINFO_EXTENSION));
    }
    if (empty($ext)) {
        $clean_uri = parse_url($uri, PHP_URL_PATH);
        $ext = strtolower(pathinfo($clean_uri, PATHINFO_EXTENSION));
    }
    if ($ext === 'php') {
        $ext = '';
    }
    
    // Fallbacks for scripts without clear extensions in path
    if (empty($ext)) {
        if (strpos($uri, 'styles.php') !== false || strpos($uri, 'css.php') !== false) {
            $ext = 'css';
        } elseif (strpos($uri, 'javascript.php') !== false || strpos($uri, 'requirejs.php') !== false || strpos($uri, 'js.php') !== false || strpos($uri, 'yui_combo.php') !== false || strpos($uri, '/esm/') !== false) {
            $ext = 'js';
        }
    }
    
    if (!empty($ext)) {
        $mimes = [
            'css'   => 'text/css; charset=utf-8',
            'js'    => 'application/javascript; charset=utf-8',
            'png'   => 'image/png',
            'jpg'   => 'image/jpeg',
            'jpeg'  => 'image/jpeg',
            'gif'   => 'image/gif',
            'svg'   => 'image/svg+xml',
            'ico'   => 'image/x-icon',
            'woff'  => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf'   => 'font/ttf',
            'json'  => 'application/json',
            'xml'   => 'application/xml',
        ];
        if (isset($mimes[$ext])) {
            $swoole_response->header('Content-Type', $mimes[$ext]);
        }
    }
    
    // Send session cookie back to the browser if active
    $sess_id = session_id();
    $sess_name = session_name();
    if (!empty($sess_id)) {
        global $CFG;
        $cookie_path = !empty($CFG->sessioncookiepath) ? $CFG->sessioncookiepath : '/';
        $cookie_domain = !empty($CFG->sessioncookiedomain) ? $CFG->sessioncookiedomain : '';
        $cookie_secure = !empty($CFG->wwwroot) && strpos($CFG->wwwroot, 'https://') === 0;
        $cookie_httponly = isset($CFG->cookiehttponly) ? (bool)$CFG->cookiehttponly : true;
        
        $swoole_response->cookie($sess_name, $sess_id, 0, $cookie_path, $cookie_domain, $cookie_secure, $cookie_httponly);
    }
    // Let Swoole handle gracefully closing the TCP connection
    $swoole_response->end($output);
});

$server->start();
