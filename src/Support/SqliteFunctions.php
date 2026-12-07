<?php

namespace ThaKladd\VectorLite\Support;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\ConnectionEstablished;
use PDO;
use ThaKladd\VectorLite\VectorLite;
use Throwable;
use WeakMap;

/**
 * Makes the COSIM and COSIM_CACHE SQL functions available on SQLite
 * connections - every one of them, not just the default one, and without
 * opening a connection that nothing has used yet.
 *
 * A SQLite function belongs to one PDO object. A Laravel connection opens
 * its PDO on first use and replaces it when it reconnects (and may have a
 * second one for reads). So the functions are registered when a hooked
 * connection opens its PDO - also for code that asks for the PDO and goes
 * straight to it - and a hook that runs before every query registers them
 * on whichever PDO the connection has by then (after a reconnect, say).
 */
class SqliteFunctions
{
    /**
     * The PDO objects the functions are registered on.
     *
     * @var WeakMap<PDO, true>|null
     */
    private static ?WeakMap $registered = null;

    /**
     * The connections that have the hook.
     *
     * @var WeakMap<Connection, true>|null
     */
    private static ?WeakMap $hooked = null;

    /**
     * The PDOs on which COSIM is the C function of the library.
     *
     * @var WeakMap<PDO, true>|null
     */
    private static ?WeakMap $native = null;

    /**
     * Libraries that would not load, with why: tried once per process.
     *
     * @var array<string, string>
     */
    private static array $failed = [];

    /**
     * Whether the last PDO took the library - what a connection not opened
     * yet will most likely do - and if not, why.
     */
    private static ?bool $loads = null;

    private static ?string $reason = null;

    /**
     * Hooks every connection the application has made, and every one it
     * makes from now on. Called once, from the service provider.
     */
    public static function boot(Application $app): void
    {
        if (! $app->bound('db')) {
            return;
        }

        try {
            foreach ($app->make('db')->getConnections() as $connection) {
                self::hook($connection);
            }

            if (class_exists(ConnectionEstablished::class)) {
                $app->make('events')->listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
                    self::hook($event->connection);
                });
            } else {
                // A Laravel without that event: the default connection up front
                // (its PDO still isn't opened by this), the others when a
                // vector query or a clustered model first uses them.
                self::hook($app->make('db')->connection());
            }
        } catch (Throwable) {
            // No usable database configuration - nothing to register on.
        }
    }

    /**
     * Makes sure the functions exist on this connection: now if it is
     * connected, and on whichever PDO it has when it runs a query. Does
     * nothing for other drivers.
     */
    public static function hook(ConnectionInterface $connection): void
    {
        if (! $connection instanceof Connection || $connection->getDriverName() !== 'sqlite') {
            return;
        }

        self::$hooked ??= new WeakMap;
        if (isset(self::$hooked[$connection])) {
            return;
        }
        self::$hooked[$connection] = true;

        $connection->beforeExecuting(static function ($query, $bindings, Connection $connection): void {
            self::ensure($connection);
        });

        // Already open: someone may go straight to the PDO, past the hook.
        foreach ([$connection->getRawPdo(), $connection->getRawReadPdo()] as $pdo) {
            if ($pdo instanceof PDO) {
                self::register($pdo);
            }
        }

        // Not open yet: registered the moment it opens.
        $pdo = $connection->getRawPdo();
        if ($pdo instanceof Closure) {
            $connection->setPdo(self::registeringOnOpen($pdo));
        }
        $readPdo = $connection->getRawReadPdo();
        if ($readPdo instanceof Closure) {
            $connection->setReadPdo(self::registeringOnOpen($readPdo));
        }
    }

    /**
     * Wraps the closure a connection opens its PDO with, so that the
     * functions are there before anything can use it.
     */
    private static function registeringOnOpen(Closure $open): Closure
    {
        return static function () use ($open) {
            $pdo = $open();
            if ($pdo instanceof PDO) {
                self::register($pdo);
            }

            return $pdo;
        };
    }

    /**
     * Registers the functions on the PDO objects the connection is about to
     * query with, unless they already have them.
     */
    public static function ensure(Connection $connection): void
    {
        $pdo = $connection->getRawPdo();
        if ($pdo === null) {
            // Disconnected (e.g. between two Octane requests). The query that
            // is about to run reconnects anyway; do it now to get at the PDO.
            try {
                $connection->reconnect();
            } catch (Throwable) {
                return;
            }
            $pdo = $connection->getRawPdo();
        }

        if ($pdo instanceof Closure) {
            $pdo = $connection->getPdo();
        }
        if ($pdo instanceof PDO && ! isset(self::$registered[$pdo])) {
            self::register($pdo);
        }

        $readPdo = $connection->getRawReadPdo();
        if ($readPdo === null) {
            return;
        }
        if ($readPdo instanceof Closure) {
            $readPdo = $connection->getReadPdo();
        }
        self::register($readPdo);
    }

    /**
     * Registers COSIM, COSIM_CACHE and COSIM_HEX on a SQLite PDO object.
     */
    public static function register(PDO $pdo): void
    {
        self::$registered ??= new WeakMap;
        if (isset(self::$registered[$pdo])) {
            return;
        }

        // Pdo\Sqlite (PHP 8.4's PDO::connect()) has createFunction(); a plain
        // PDO object has the older sqliteCreateFunction().
        $createFunction = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
        if (! method_exists($pdo, $createFunction)) {
            return;
        }

        // The same vectors always give the same similarity.
        $flags = match (true) {
            defined('Pdo\Sqlite::DETERMINISTIC') => (int) constant('Pdo\Sqlite::DETERMINISTIC'),
            defined('PDO::SQLITE_DETERMINISTIC') => (int) constant('PDO::SQLITE_DETERMINISTIC'),
            default => 0,
        };

        $pdo->{$createFunction}('COSIM_CACHE', [VectorLite::class, 'cosineSimilarityBinaryCache'], -1, $flags);
        $pdo->{$createFunction}('COSIM', [VectorLite::class, 'cosineSimilarityBinary'], -1, $flags);
        // For a database that keeps its text in UTF-16: PHP is handed every
        // argument of a function as text, so packed bytes - stored as a blob
        // or not - would arrive converted. As hex digits they arrive as they are.
        $pdo->{$createFunction}('COSIM_HEX', [VectorLite::class, 'cosineSimilarityHex'], 2, $flags);

        self::$registered[$pdo] = true;

        self::loadLibrary($pdo);
    }

    /**
     * COSIM in C: the library of FFI is also an SQLite extension, with a
     * COSIM for exactly two arguments - which SQLite prefers to the PHP one
     * above, registered for any number. Loaded where the PDO can load an
     * extension: PHP 8.4's Pdo\Sqlite, which Laravel 11 and later open on
     * PHP 8.4 and later, with an SQLite that allows it. Anywhere else, or
     * when it fails, COSIM stays the PHP function, with the same results.
     * Neither the "ffi" extension nor php.ini is involved.
     */
    private static function loadLibrary(PDO $pdo): void
    {
        if (! config('vector-lite.sqlite_extension', true)) {
            self::unused('"vector-lite.sqlite_extension" is off');

            return;
        }

        if (! method_exists($pdo, 'loadExtension')) {
            self::unused(PHP_VERSION_ID < 80400
                ? 'PHP '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.' can not load SQLite extensions through PDO - PHP 8.4 can'
                : 'this PDO can not load SQLite extensions (a '.get_class($pdo).', not the Pdo\\Sqlite of PDO::connect(), or an SQLite built without them)');

            return;
        }

        $path = VectorLiteFfi::libraryPath();
        if ($path === null) {
            $configured = config('vector-lite.ffi.library_path');
            self::unused(is_string($configured) && $configured !== ''
                ? "the library [{$configured}] does not exist"
                : 'no library is shipped for '.PHP_OS_FAMILY.'/'.php_uname('m').' - compile resources/c/dot_product.c and set "vector-lite.ffi.library_path"');

            return;
        }

        if (isset(self::$failed[$path])) {
            self::unused(self::$failed[$path]);

            return;
        }

        try {
            $pdo->loadExtension($path);
        } catch (Throwable $exception) {
            // E.g. a library built from an older version of the file, or
            // without sqlite3ext.h: the PHP function stays.
            self::$failed[$path] = "the library [{$path}] does not load as an SQLite extension: ".$exception->getMessage();
            self::unused(self::$failed[$path]);

            return;
        }

        self::$native ??= new WeakMap;
        self::$native[$pdo] = true;
        self::$loads = true;
        self::$reason = null;
    }

    private static function unused(string $reason): void
    {
        self::$loads = false;
        self::$reason = $reason;
    }

    /**
     * Whether COSIM is the C function on this connection. One not opened
     * yet most likely does what the last one did.
     */
    public static function computesInC(ConnectionInterface $connection): bool
    {
        if (! $connection instanceof Connection) {
            return false;
        }

        $pdo = $connection->getRawPdo();
        if ($pdo instanceof PDO) {
            return self::$native !== null && isset(self::$native[$pdo]);
        }

        return self::$loads === true;
    }

    /**
     * For `php artisan vector-lite:status`: opens the connection.
     *
     * @return array{c: bool, reason: ?string}
     */
    public static function status(Connection $connection): array
    {
        self::hook($connection);
        $pdo = $connection->getPdo();
        self::register($pdo);

        $c = self::computesInC($connection);

        return ['c' => $c, 'reason' => $c ? null : (self::$reason ?? 'unknown')];
    }

    /**
     * Forget which libraries failed, e.g. between tests.
     */
    public static function reset(): void
    {
        self::$failed = [];
        self::$loads = null;
        self::$reason = null;
    }
}
