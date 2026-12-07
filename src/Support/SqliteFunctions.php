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
     * Hooks every connection the application has made, and every one it
     * makes from now on. Called once, from the service provider.
     */
    public static function boot(Application $app): void
    {
        if (! $app->bound('db')) {
            return;
        }

        try {
            foreach ($app['db']->getConnections() as $connection) {
                self::hook($connection);
            }

            if (class_exists(ConnectionEstablished::class)) {
                $app['events']->listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
                    self::hook($event->connection);
                });
            } else {
                // A Laravel without that event: the default connection up front
                // (its PDO still isn't opened by this), the others when a
                // vector query or a clustered model first uses them.
                self::hook($app['db']->connection());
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
     * Registers COSIM and COSIM_CACHE on a SQLite PDO object.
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

        self::$registered[$pdo] = true;
    }
}
