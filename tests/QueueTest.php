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

use Helmich\MongoMock\MockDatabase;
use League\Event\Emitter;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use TaskScheduler\Queue;
use TaskScheduler\Scheduler;
use TaskScheduler\WorkerFactoryInterface;
use TaskScheduler\WorkerManager;

class QueueTest extends TestCase
{
    protected $queue;
    protected $scheduler;
    protected $called = 0;
    protected $mongodb;

    public function setUp(): void
    {
        $this->mongodb = new MockDatabase();
        $this->scheduler = new Scheduler($this->mongodb, $this->createMock(LoggerInterface::class));
        $this->resetSystemVQueues();
        $this->queue = $this->buildQueue();
    }

    public function tearDown(): void
    {
        $this->resetSystemVQueues();

        // Queue::cleanup() blocks SIGCHLD while it waits for the worker manager and
        // Queue::process() registers signal handlers, do not leak that into other tests.
        pcntl_signal(SIGCHLD, SIG_DFL);
        pcntl_sigprocmask(SIG_UNBLOCK, [SIGCHLD]);
    }

    public function testProcess()
    {
        $this->assertNull($this->queue->process());
    }

    public function testCleanupBySignalExitsWithCodeZero()
    {
        $this->queue->cleanup(SIGTERM);
        $this->assertSame(0, self::getProperty('exit_code')->getValue($this->queue));
    }

    public function testProcessExitsWithCodeOneIfMainFails()
    {
        $queue = $this->buildQueue(['loop', 'exit', 'main']);
        $queue->method('main')->willThrowException(new \RuntimeException('boom'));

        $queue->process();

        $this->assertSame(1, self::getProperty('exit_code')->getValue($queue));
    }

    public function testHandleJobSendsJobToWorkerManager()
    {
        $id = new ObjectId();
        $this->attachQueues($this->queue);

        $method = self::getMethod('handleJob');
        $method->invokeArgs($this->queue, [['_id' => $id, 'status' => 0]]);

        $received = msg_receive($this->jobQueue(), 0, $type, 16384, $msg, true, MSG_IPC_NOWAIT);
        $this->assertTrue($received);
        $this->assertSame(WorkerManager::TYPE_JOB, $type);
        $this->assertEquals($id, $msg['_id']);
    }

    /**
     * A full systemv queue must neither block the queue process nor throw (the application
     * error handler turns the warning of msg_send() into an exception).
     */
    public function testHandleJobWithFullQueueDoesNotBlockOrThrow()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('failed to send job to worker manager'), $this->anything());

        $queue = $this->buildQueue(['loop', 'exit'], $logger);
        $this->attachQueues($queue);
        self::getProperty('job_send_timeout')->setValue($queue, 0.2);
        $this->fillQueue($this->jobQueue());

        $start = microtime(true);
        $method = self::getMethod('handleJob');
        $result = $method->invokeArgs($queue, [['_id' => new ObjectId(), 'status' => 0]]);

        $this->assertSame($queue, $result);
        $this->assertLessThan(5, microtime(true) - $start);
    }

    public function testHandleJobSucceedsIfWorkerManagerFreesQueueInTime()
    {
        $queue = $this->buildQueue();
        $this->attachQueues($queue);
        self::getProperty('job_send_timeout')->setValue($queue, 5);
        $this->fillQueue($this->jobQueue());

        // free the queue shortly after handleJob() started to retry
        $pid = pcntl_fork();

        if (0 === $pid) {
            usleep(300000);

            while (msg_receive($this->jobQueue(), 0, $type, 16384, $msg, true, MSG_IPC_NOWAIT)) {
            }

            exit(0);
        }

        $id = new ObjectId();
        $method = self::getMethod('handleJob');
        $method->invokeArgs($queue, [['_id' => $id, 'status' => 0]]);
        pcntl_waitpid($pid, $status);

        $found = false;

        while (msg_receive($this->jobQueue(), 0, $type, 16384, $msg, true, MSG_IPC_NOWAIT)) {
            if (WorkerManager::TYPE_JOB === $type && isset($msg['_id']) && $msg['_id'] == $id) {
                $found = true;
            }
        }

        $this->assertTrue($found);
    }

    /**
     * The queue only reads the event queue, jobs for the worker manager must stay untouched.
     */
    public function testFetchEventsOnlyConsumesEventQueue()
    {
        $emitter = new Emitter();
        $spawned = [];
        $emitter->addListener('taskscheduler.onWorkerSpawn', function ($event, $id = null) use (&$spawned) {
            $spawned[] = $id;
        });

        $queue = $this->buildQueue(['loop', 'exit'], null, $emitter);
        $this->attachQueues($queue);

        $workerId = new ObjectId();
        msg_send($this->jobQueue(), WorkerManager::TYPE_JOB, ['_id' => new ObjectId(), 'status' => 0]);
        msg_send($this->eventQueue(), WorkerManager::TYPE_WORKER_SPAWN, ['_id' => $workerId, 'pid' => 1]);

        $method = self::getMethod('fetchEvents');
        $method->invokeArgs($queue, []);

        $this->assertCount(1, $spawned);
        $this->assertEquals($workerId, $spawned[0]);
        $this->assertSame(1, msg_stat_queue($this->jobQueue())['msg_qnum']);
        $this->assertSame(0, msg_stat_queue($this->eventQueue())['msg_qnum']);
    }

    public function testFetchEventsLogsUnknownMessageTypes()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('unknown systemv message type [99]'), $this->anything());

        $queue = $this->buildQueue(['loop', 'exit'], $logger);
        $this->attachQueues($queue);
        msg_send($this->eventQueue(), 99, ['foo' => 'bar']);

        $method = self::getMethod('fetchEvents');
        $method->invokeArgs($queue, []);
    }

    public function testCheckQueueFillWarnsIfQueueFillsUp()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('filling up'), $this->anything());

        $queue = $this->buildQueue(['loop', 'exit'], $logger);
        $this->attachQueues($queue);

        for ($i = 0; $i < 11; ++$i) {
            msg_send($this->jobQueue(), 99, ['i' => $i]);
        }

        $method = self::getMethod('checkQueueFill');
        $method->invokeArgs($queue, []);
        // throttled: a second call within 60 seconds must not log again
        $method->invokeArgs($queue, []);
    }

    public function testCheckQueueFillSilentIfQueueIsEmpty()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $queue = $this->buildQueue(['loop', 'exit'], $logger);
        $this->attachQueues($queue);

        $method = self::getMethod('checkQueueFill');
        $method->invokeArgs($queue, []);
    }

    public function testHeartbeatTouchesFile()
    {
        $file = sys_get_temp_dir().'/queue-alive';
        @unlink($file);

        $method = self::getMethod('heartbeat');
        $method->invokeArgs($this->queue, []);

        $this->assertFileExists($file);
        $this->assertLessThanOrEqual(2, time() - filemtime($file));
    }

    /**
     * The heartbeat is diagnostics only, a failing touch() (the application error handler turns
     * the warning into an exception) must never terminate the queue.
     */
    public function testHeartbeatNeverThrows()
    {
        $file = sys_get_temp_dir().'/queue-alive';
        @unlink($file);
        mkdir($file);

        try {
            $method = self::getMethod('heartbeat');
            $method->invokeArgs($this->queue, []);
            $this->addToAssertionCount(1);
        } finally {
            @rmdir($file);
        }
    }

    protected function buildQueue(array $methods = ['loop', 'exit'], ?LoggerInterface $logger = null, ?Emitter $emitter = null)
    {
        $called = &$this->called;
        $this->called = 0;

        $queue = $this->getMockBuilder(Queue::class)
            ->setConstructorArgs([
                $this->scheduler,
                $this->mongodb,
                $this->createMock(WorkerFactoryInterface::class),
                $logger ?? $this->createMock(LoggerInterface::class),
                $emitter,
            ])
            ->setMethods($methods)
            ->getMock();

        $queue->method('loop')
            ->will(
                $this->returnCallback(function () use (&$called) {
                    if (0 === $called) {
                        ++$called;

                        return true;
                    }

                    return false;
                })
            );
        $queue->method('exit')
            ->will(
                $this->returnCallback(function () {
                    return true;
                })
            );

        return $queue;
    }

    protected function attachQueues(Queue $queue): void
    {
        self::getProperty('queue')->setValue($queue, $this->jobQueue());
        self::getProperty('events')->setValue($queue, $this->eventQueue());
    }

    protected function jobQueue()
    {
        return msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 't'));
    }

    protected function eventQueue()
    {
        return msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 'e'));
    }

    protected function resetSystemVQueues(): void
    {
        msg_remove_queue($this->jobQueue());
        msg_remove_queue($this->eventQueue());
    }

    /**
     * Fill a systemv queue until it is full (non blocking).
     */
    protected function fillQueue($queue): int
    {
        $count = 0;

        foreach ([900, 200, 50, 0] as $size) {
            while (true) {
                try {
                    if (!msg_send($queue, 99, ['x' => str_repeat('x', $size)], true, false, $errno)) {
                        break;
                    }
                } catch (\Throwable $e) {
                    // phpunit turns the warning of a full queue into an exception
                    break;
                }

                ++$count;
            }
        }

        $this->assertGreaterThan(0, $count);

        return $count;
    }

    protected static function getProperty($name): ReflectionProperty
    {
        $class = new ReflectionClass(Queue::class);
        $property = $class->getProperty($name);
        $property->setAccessible(true);

        return $property;
    }

    protected static function getMethod($name): ReflectionMethod
    {
        $class = new ReflectionClass(Queue::class);
        $method = $class->getMethod($name);
        $method->setAccessible(true);

        return $method;
    }
}
