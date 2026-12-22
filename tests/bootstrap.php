<?php

declare(strict_types=1);

/**
 * TaskScheduler
 *
 * @author      gyselroth™  (http://www.gyselroth.com)
 * @copyright   Copryright (c) 2017-2026 gyselroth GmbH (https://gyselroth.com)
 * @license     MIT https://opensource.org/licenses/MIT
 */

/*
 * PHPUnit bootstrap.
 *
 * The test suite runs against a real MongoDB. The scheduler uses change streams
 * and transactions, both require a replica set. A single node replica set is
 * enough: start mongod with "--replSet rs0", this bootstrap initiates the
 * replica set if this was not done yet and waits until the node is primary.
 *
 * Environment:
 *  - MONGODB_URI           connection string (default see phpunit.xml)
 *  - MONGODB_REPLSET_HOST  host:port the node announces in the replica set config
 *                          (must be reachable from the node itself, default localhost:27017)
 */

use MongoDB\Driver\Command;
use MongoDB\Driver\Exception\CommandException;
use MongoDB\Driver\Exception\Exception as MongoDBException;
use MongoDB\Driver\Manager;

require __DIR__.'/../vendor/autoload.php';

(static function (): void {
    $uri = getenv('MONGODB_URI') ?: 'mongodb://127.0.0.1:27017/?directConnection=true';
    $host = getenv('MONGODB_REPLSET_HOST') ?: 'localhost:27017';
    $manager = new Manager($uri);

    $fail = static function (string $message) use ($uri): void {
        fwrite(STDERR, PHP_EOL.'MongoDB test setup failed ['.$uri.']: '.$message.PHP_EOL);
        exit(1);
    };

    // Wait for the server itself (the CI service container may still be starting).
    $deadline = time() + 30;

    while (true) {
        try {
            $manager->executeCommand('admin', new Command(['ping' => 1]));

            break;
        } catch (MongoDBException $e) {
            if (time() >= $deadline) {
                $fail('server not reachable: '.$e->getMessage());
            }

            usleep(500000);
        }
    }

    // Initiate the replica set if required.
    try {
        $manager->executeCommand('admin', new Command(['replSetGetStatus' => 1]));
    } catch (CommandException $e) {
        switch ($e->getCode()) {
            case 94: // NotYetInitialized
                $manager->executeCommand('admin', new Command([
                    'replSetInitiate' => [
                        '_id' => 'rs0',
                        'members' => [
                            ['_id' => 0, 'host' => $host],
                        ],
                    ],
                ]));

                break;
            case 76: // NoReplicationEnabled
                $fail('mongod must run as replica set (start it with --replSet rs0)');
                // no break: $fail() exits
            default:
                $fail($e->getMessage());
        }
    }

    // Wait until the node was elected primary.
    $deadline = time() + 30;

    while (true) {
        $hello = $manager->executeCommand('admin', new Command(['hello' => 1]))->toArray()[0];

        if (!empty($hello->isWritablePrimary)) {
            break;
        }

        if (time() >= $deadline) {
            $fail('replica set member did not become primary');
        }

        usleep(250000);
    }
})();
