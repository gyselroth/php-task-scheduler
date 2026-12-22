<?php

declare(strict_types=1);

/**
 * TaskScheduler
 *
 * @author      gyselroth™  (http://www.gyselroth.com)
 * @copyright   Copryright (c) 2017-2026 gyselroth GmbH (https://gyselroth.com)
 * @license     MIT https://opensource.org/licenses/MIT
 */

namespace TaskScheduler\Testsuite;

use MongoDB\Client;
use MongoDB\Database;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Base class for tests which need a MongoDB (see tests/bootstrap.php).
 *
 * Every test gets its own, empty database which is dropped afterwards,
 * so tests can neither see nor influence each other.
 */
abstract class MongoTestCase extends TestCase
{
    /**
     * @var Database|null
     */
    protected $mongodb;

    /**
     * @var Client|null
     */
    private $mongoClient;

    /**
     * Pid of the process which created the database.
     *
     * @var int|false
     */
    private $ownerPid = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ownerPid = getmypid();
        // No persistent client: some tests fork processes which use the inherited client
        // (e.g. WorkerManager::sendCancellationNotification()). With the default persistent
        // client all later tests would share its connections and its session pool (lsid)
        // and could get the results of retryable writes done by such a child.
        $this->mongoClient = new Client(
            getenv('MONGODB_URI') ?: 'mongodb://127.0.0.1:27017/?directConnection=true',
            [],
            ['disableClientPersistence' => true]
        );

        $this->mongodb = $this->mongoClient->selectDatabase(
            'taskscheduler_test_'.bin2hex(random_bytes(6))
        );
    }

    protected function tearDown(): void
    {
        // Only the process which created the database drops it, never a forked child.
        if (null !== $this->mongodb && $this->ownerPid === getmypid()) {
            $this->mongodb->drop();
        }

        $this->mongodb = null;
        $this->mongoClient = null;

        parent::tearDown();
    }

    /**
     * Logger mock without expectations. With the environment variable TEST_LOG=1 warnings and
     * errors (including the exception) are written to STDERR, the production code catches and
     * logs most failures, without the log a failing test often shows only a wrong status.
     */
    protected function createTestLogger(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);

        if (!getenv('TEST_LOG')) {
            return $logger;
        }

        foreach (['emergency', 'alert', 'critical', 'error', 'warning'] as $level) {
            $logger->method($level)->willReturnCallback(
                static function ($message, array $context = []) use ($level): void {
                    $line = '['.$level.'] '.$message;
                    $e = $context['exception'] ?? null;

                    if ($e instanceof \Throwable) {
                        $line .= ' => '.get_class($e).' ('.$e->getCode().'): '.$e->getMessage()
                            .' in '.$e->getFile().':'.$e->getLine();
                    }

                    fwrite(STDERR, $line.PHP_EOL);
                }
            );
        }

        return $logger;
    }

    /**
     * Run the callback with an error handler which turns every PHP warning (also with @)
     * into an ErrorException, like the application error handler the production code is
     * written for (e.g. msg_send() on a full System V queue). PHPUnit < 10 did the same.
     *
     * @return mixed
     */
    protected function withErrorExceptions(callable $callback)
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }
}
