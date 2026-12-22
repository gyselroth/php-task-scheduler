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

use MongoDB\BSON\ObjectId;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use TaskScheduler\Exception\InvalidArgumentException;
use TaskScheduler\JobInterface;
use TaskScheduler\Scheduler;
use TaskScheduler\Worker;
use TaskScheduler\WorkerFactoryInterface;
use TaskScheduler\WorkerManager;

class WorkerManagerTest extends MongoTestCase
{
    protected $manager;
    protected $called = 1;
    protected $scheduler;

    public function setUp(): void
    {
        parent::setUp();
        $this->scheduler = new Scheduler($this->mongodb, $this->createMock(LoggerInterface::class));
        $worker = $this->createMock(Worker::class);
        $factory = $this->createMock(WorkerFactoryInterface::class);

        //make sure we provide a worker process which is long enaugh alive to run tests
        $factory->method('buildWorker')->willReturnCallback(function () use ($worker) {
            sleep(2);

            return $worker;
        });

        msg_remove_queue(msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 't')));
        msg_remove_queue(msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 'e')));
        $called = &$this->called;
        $this->manager = $this->getMockBuilder(WorkerManager::class)
            ->setConstructorArgs([$this->mongodb, $factory, $this->createMock(LoggerInterface::class), $this->scheduler])
            ->onlyMethods(['loop', 'exit'])
            ->getMock();

        $this->manager->method('loop')
            ->willReturnCallback(function () use (&$called) {
                if (0 === $called) {
                    return false;
                }

                --$called;

                return true;
            });
        $this->manager->method('exit')
            ->willReturn(true);
    }

    public function tearDown(): void
    {
        // Workers still running (each mocked worker lives about two seconds) would report
        // to the message queues which the next test removes (msg_send() warnings), kill them.
        // The SIGCHLD handler registered by process() stays bound to this manager: if it runs
        // after the next setUp() removed the message queues it reports to an invalid queue.
        // Therefore block SIGCHLD, reap the workers here and reset the handler.
        pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD]);

        foreach (self::getMethod('getForks')->invokeArgs($this->manager, []) as $pid) {
            @posix_kill((int) $pid, SIGKILL);
            pcntl_waitpid((int) $pid, $status);
        }

        self::getProperty('forks')->setValue($this->manager, []);
        pcntl_signal(SIGCHLD, SIG_DFL);
        pcntl_sigprocmask(SIG_UNBLOCK, [SIGCHLD]);

        parent::tearDown();
    }

    public function testStartInitialDefaultWorkers()
    {
        $this->manager->process();
        $this->assertSame(1, $this->manager->count());
    }

    public function testStartTwoInitialDynamicWorkers()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 2,
        ]);

        $this->manager->process();
        $this->assertSame(2, $this->manager->count());
    }

    public function testTerminateStartedWorkers()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 2,
            WorkerManager::OPTION_MAX_CHILDREN => 4,
        ]);

        $this->manager->process();

        $method = self::getMethod('getForks');
        $forks = $method->invokeArgs($this->manager, []);
        $this->assertCount(2, $forks);

        foreach ($forks as $pid) {
            $this->assertNotSame(false, posix_getpgid($pid));
        }

        $this->manager->cleanup(SIGKILL);

        foreach ($forks as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertFalse(posix_getpgid($pid));
        }
    }

    public function testStartTwoStaticWorkers()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 2,
            WorkerManager::OPTION_PM => WorkerManager::PM_STATIC,
        ]);

        $this->manager->process();
        $this->assertSame(2, $this->manager->count());
    }

    public function testOndemandWorkersNoJobs()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_PM => WorkerManager::PM_ONDEMAND,
        ]);

        $this->manager->process();
        $this->assertSame(0, $this->manager->count());
    }

    public function testOndemandWorkersOneJob()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_PM => WorkerManager::PM_ONDEMAND,
            WorkerManager::OPTION_MIN_CHILDREN => 0,
        ]);

        $queue = msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 't'));
        msg_send($queue, WorkerManager::TYPE_JOB, [
            '_id' => new ObjectId(),
            'status' => JobInterface::STATUS_WAITING,
            'options' => [
                'force_spawn' => false,
                'at' => 0,
            ],
        ]);

        $this->manager->process();
        $this->assertSame(1, $this->manager->count());
    }

    public function testDynamicWorkersUntilMax()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 0,
            WorkerManager::OPTION_MAX_CHILDREN => 2,
            WorkerManager::OPTION_PM => WorkerManager::PM_DYNAMIC,
        ]);

        //pcntl_signal(SIGTERM, function(){});
        //pcntl_signal(SIGCHLD, function (){});
        $queue = msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 't'));

        for ($i = 0; $i <= 8; ++$i) {
            msg_send($queue, WorkerManager::TYPE_JOB, [
                '_id' => new ObjectId(),
                'status' => JobInterface::STATUS_WAITING,
                'options' => [
                    'force_spawn' => false,
                    'at' => 0,
                ],
            ]);
        }

        $this->called = 3;
        $this->assertSame(0, $this->manager->count());
        $this->manager->process();
        $this->assertSame(2, $this->manager->count());
    }

    public function testForceSpawnWorker()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 1,
            WorkerManager::OPTION_PM => WorkerManager::PM_STATIC,
        ]);

        $queue = msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 't'));
        msg_send($queue, WorkerManager::TYPE_JOB, [
            '_id' => new ObjectId(),
            'status' => JobInterface::STATUS_WAITING,
            'options' => [
                'force_spawn' => true,
                'at' => 0,
            ],
        ]);

        $this->called = 1;
        $this->manager->process();
        $this->assertSame(2, $this->manager->count());
    }

    /*public function testCancelEvent()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 1,
            WorkerManager::OPTION_PM => WorkerManager::PM_DYNAMIC,
        ]);

        $job = new ObjectId();
        $queue = msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 't'));

        $map = self::getProperty('job_map');
        $forks = self::getProperty('forks');

        $this->called = 1;
        $this->manager->process();

        msg_send($queue, WorkerManager::TYPE_EVENT, [
            'status' => JobInterface::STATUS_CANCELED,
            'job' => $job,
        ]);

        $forks_property = self::getProperty('forks');
        $forks = $forks_property->getValue($this->manager);
        $this->assertSame(1, count($forks));
        $key = key($forks);

        $map_property = self::getProperty('job_map');
        $map_property->setValue($this->manager, [
            (string) $key => $job,
        ]);
        $this->assertSame(1, count($map_property->getValue($this->manager)));

        $this->called = 1;
        $this->manager->process();

        $map = $map_property->getValue($this->manager);
        $this->assertSame(0, count($map));
        $this->assertSame(1, count($forks));
    }*/

    public function testForceSpawnPostponedWorker()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 0,
            WorkerManager::OPTION_PM => WorkerManager::PM_STATIC,
        ]);

        $queue = msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 't'));
        msg_send($queue, WorkerManager::TYPE_JOB, [
            '_id' => new ObjectId(),
            'status' => JobInterface::STATUS_WAITING,
            'options' => [
                'force_spawn' => true,
                'at' => time() + 10,
            ],
        ]);

        $this->manager->process();
        $this->assertSame(0, $this->manager->count());
        $this->called = 3;

        //hook into the protected queue and reduce the time to wait
        $jobs_property = self::getProperty('onhold');
        $jobs = $jobs_property->getValue($this->manager);
        $jobs[key($jobs)]['options']['at'] = time() - 15;
        $jobs_property->setValue($this->manager, $jobs);

        $this->manager->process();
        $this->assertSame(1, $this->manager->count());
    }

    public function testWorkerRetryClaimPreventsDuplicateOrphanReschedule()
    {
        $job = $this->scheduler->addJob(
            \TaskScheduler\Testsuite\Mock\SuccessJobMock::class,
            ['foo' => 'orphan'],
            [Scheduler::OPTION_RETRY => 2]
        );

        // Simulate the worker having won the shared retry-scheduling claim
        // before the orphan notification reaches the worker manager.
        $collection = $this->mongodb->{$this->scheduler->getJobQueue()};
        $collection->updateOne(
            ['_id' => $job->getId()],
            ['$set' => [
                'status' => JobInterface::STATUS_FAILED,
                'reschedule_claimed' => true,
            ]]
        );

        $method = self::getMethod('handleOrphanedJob');
        $method->invoke($this->manager, $job->toArray());

        $this->assertCount(
            0,
            iterator_to_array($this->scheduler->getJobs())
        );
    }

    public function testMinChildrenGreaterThanMaxChildren()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 3,
            WorkerManager::OPTION_MAX_CHILDREN => 2,
        ]);
    }

    public function testNotExistingProcessHandlingOption()
    {
        $this->expectException(InvalidArgumentException::class);

        $this->manager->setOptions([
            WorkerManager::OPTION_PM => 'foo',
        ]);
    }

    public function testMinChildrenInteger()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 'foo',
        ]);
    }

    public function testMaxChildrenInteger()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->manager->setOptions([
            WorkerManager::OPTION_MAX_CHILDREN => 'foo',
        ]);
    }

    public function testNotExistingOption()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->manager->setOptions([
            'bar' => 'foo',
        ]);
    }

    /**
     * Several workers can exit while only one SIGCHLD is delivered (the kernel coalesces
     * signals of the same type): all of them must be reaped and removed by a single call.
     */
    public function testExitWorkerReapsAllExitedWorkers()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 2,
            WorkerManager::OPTION_MAX_CHILDREN => 4,
        ]);

        $this->manager->process();
        $pids = array_values(self::getMethod('getForks')->invokeArgs($this->manager, []));
        $this->assertCount(2, $pids);

        // process() registered an async SIGCHLD handler which would reap (and respawn) the
        // workers on its own: do not respawn and hold back the signal to get exactly one call.
        self::getProperty('min_children')->setValue($this->manager, 0);
        pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD]);

        try {
            foreach ($pids as $pid) {
                posix_kill($pid, SIGKILL);
            }

            usleep(300000);

            // both workers are dead but still registered
            $this->assertSame(2, $this->manager->count());

            // a single SIGCHLD for two exited workers
            $this->manager->exitWorker(SIGCHLD, ['pid' => $pids[0]]);

            $this->assertSame(0, $this->manager->count());
        } finally {
            pcntl_sigprocmask(SIG_UNBLOCK, [SIGCHLD]);
            pcntl_signal_dispatch();
        }

        foreach ($pids as $pid) {
            $this->assertFalse(posix_getpgid($pid));
        }
    }

    public function testReapWorkersRemovesForksOfNonExistingProcesses()
    {
        $forks = self::getProperty('forks');
        $forks->setValue($this->manager, [(string) new ObjectId() => 99999999]);
        $this->assertSame(1, $this->manager->count());

        self::getMethod('reapWorkers')->invokeArgs($this->manager, [SIGCHLD]);

        $this->assertSame(0, $this->manager->count());
    }

    public function testReapWorkersKeepsRunningWorkers()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 2,
            WorkerManager::OPTION_MAX_CHILDREN => 4,
        ]);

        $this->manager->process();
        self::getMethod('reapWorkers')->invokeArgs($this->manager, [SIGCHLD]);

        $this->assertSame(2, $this->manager->count());
        $this->manager->cleanup(SIGKILL);
    }

    /**
     * The informational events to the queue process must never block or throw if the queue is
     * full (the application error handler turns the warning of msg_send() into an exception).
     */
    public function testSendMessageDropsEventIfQueueIsFull()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 0,
            WorkerManager::OPTION_MAX_CHILDREN => 2,
        ]);

        $this->called = 0;
        $this->manager->process();

        $events = msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 'e'));
        $count = 0;

        foreach ([900, 200, 50, 0] as $size) {
            while (true) {
                // @: a full queue raises a warning (EAGAIN), that is the expected end
                if (!@msg_send($events, 99, ['x' => str_repeat('x', $size)], true, false, $errno)) {
                    break;
                }

                ++$count;
            }
        }

        $this->assertGreaterThan(0, $count);

        $start = microtime(true);
        $method = self::getMethod('sendMessage');
        $result = $this->withErrorExceptions(function () use ($method) {
            return $method->invokeArgs($this->manager, [WorkerManager::TYPE_WORKER_SPAWN, [
                '_id' => new ObjectId(),
                'pid' => 1,
            ]]);
        });

        $this->assertFalse($result);
        $this->assertLessThan(5, microtime(true) - $start);
    }

    public function testSendMessageUsesEventQueueNotJobQueue()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 0,
        ]);

        $this->called = 0;
        $this->manager->process();

        $method = self::getMethod('sendMessage');
        $this->assertTrue($method->invokeArgs($this->manager, [WorkerManager::TYPE_WORKER_SPAWN, [
            '_id' => new ObjectId(),
            'pid' => 1,
        ]]));

        $jobs = msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 't'));
        $events = msg_get_queue(ftok(__DIR__.'/../src/Queue.php', 'e'));
        $this->assertSame(0, msg_stat_queue($jobs)['msg_qnum']);
        $this->assertSame(1, msg_stat_queue($events)['msg_qnum']);
    }

    public function testCleanupWaitsForWorkersAndStopsSpawning()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 2,
            WorkerManager::OPTION_MAX_CHILDREN => 4,
        ]);

        $this->manager->process();
        $forks = self::getMethod('getForks')->invokeArgs($this->manager, []);
        $this->assertCount(2, $forks);

        $this->manager->cleanup(SIGKILL);

        // all workers are gone (and reaped) when cleanup() returns
        $this->assertSame(0, $this->manager->count());

        foreach ($forks as $pid) {
            $this->assertFalse(posix_getpgid($pid));
        }

        // no new workers while shutting down
        self::getMethod('spawnMinimumWorkers')->invokeArgs($this->manager, []);
        $this->assertSame(0, $this->manager->count());
    }

    public function testCleanupKillsWorkersWhichDoNotTerminateInTime()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 2,
            WorkerManager::OPTION_MAX_CHILDREN => 4,
        ]);

        $this->manager->process();
        $forks = self::getMethod('getForks')->invokeArgs($this->manager, []);
        $this->assertCount(2, $forks);

        self::getProperty('shutdown_timeout')->setValue($this->manager, 1);

        // stopped workers never terminate on their own
        $start = microtime(true);
        $this->manager->cleanup(SIGSTOP);
        $this->assertGreaterThanOrEqual(1.0, microtime(true) - $start);

        // the remaining workers were killed after the timeout
        foreach ($forks as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertFalse(posix_getpgid($pid));
        }
    }

    /**
     * Resolving the job class initializes e.g. the V8 platform (threads). A process with such
     * threads must not fork workers (they hang), so the manager has to do it in a child process.
     */
    public function testCancellationNotificationRunsInSeparateProcess()
    {
        $file = sys_get_temp_dir().'/taskscheduler-notification-'.getmypid();
        @unlink($file);

        $notified = new class($file) {
            private $file;

            public function __construct($file)
            {
                $this->file = $file;
            }

            public function notification($status, $job)
            {
                file_put_contents($this->file, (string) getmypid());
            }
        };

        $container = $this->createMock(\Psr\Container\ContainerInterface::class);
        $container->method('get')->willReturn($notified);

        $job = $this->scheduler->addJob('test', ['foo' => 'bar']);
        self::getProperty('container')->setValue($this->manager, $container);

        self::getMethod('sendCancellationNotification')->invokeArgs($this->manager, [[
            '_id' => $job->getId(),
            'class' => 'test',
            'status' => JobInterface::STATUS_CANCELED,
        ]]);

        // the notification is sent asynchronously
        for ($i = 0; $i < 50 && !file_exists($file); ++$i) {
            usleep(100000);
        }

        $this->assertFileExists($file);
        $this->assertNotSame((string) getmypid(), file_get_contents($file));
        $this->assertContains((string) $job->getId(), self::getProperty('sent_notifications')->getValue($this->manager));

        // Wait until the child has finished completely: it uses the MongoDB connection
        // inherited from this process and must not use it at the same time as this process.
        pcntl_waitpid(-1, $status);
        @unlink($file);
    }

    public function testCancellationNotificationIsOnlySentOnce()
    {
        $file = sys_get_temp_dir().'/taskscheduler-notification-once-'.getmypid();
        @unlink($file);

        $notified = new class($file) {
            private $file;

            public function __construct($file)
            {
                $this->file = $file;
            }

            public function notification($status, $job)
            {
                file_put_contents($this->file, 'x', FILE_APPEND);
            }
        };

        $container = $this->createMock(\Psr\Container\ContainerInterface::class);
        $container->method('get')->willReturn($notified);

        $job = $this->scheduler->addJob('test', ['foo' => 'bar']);
        self::getProperty('container')->setValue($this->manager, $container);
        $event = ['_id' => $job->getId(), 'class' => 'test', 'status' => JobInterface::STATUS_CANCELED];

        $method = self::getMethod('sendCancellationNotification');
        $method->invokeArgs($this->manager, [$event]);
        $method->invokeArgs($this->manager, [$event]);

        for ($i = 0; $i < 50 && !file_exists($file); ++$i) {
            usleep(100000);
        }

        // see testCancellationNotificationRunsInSeparateProcess()
        pcntl_waitpid(-1, $status);
        $this->assertSame('x', file_get_contents($file));
        @unlink($file);
    }

    /**
     * A worker process must end without the regular PHP shutdown (a child of a process with an
     * initialized V8 platform would hang there forever).
     */
    public function testWorkerProcessEndsWithoutPhpShutdown()
    {
        $this->manager->setOptions([
            WorkerManager::OPTION_MIN_CHILDREN => 1,
            WorkerManager::OPTION_MAX_CHILDREN => 1,
        ]);

        // the signal handler of process() must not reap the worker before this test does
        pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD]);

        try {
            $this->manager->process();
            $pids = array_values(self::getMethod('getForks')->invokeArgs($this->manager, []));
            $this->assertCount(1, $pids);

            // the mocked worker returns after about two seconds, then the process ends
            pcntl_waitpid($pids[0], $status);

            $this->assertTrue(pcntl_wifsignaled($status));
            $this->assertSame(SIGKILL, pcntl_wtermsig($status));
        } finally {
            pcntl_sigprocmask(SIG_UNBLOCK, [SIGCHLD]);
            pcntl_signal_dispatch();
        }
    }

    public function testHeartbeatTouchesFile()
    {
        $file = sys_get_temp_dir().'/manager-alive';
        @unlink($file);

        self::getMethod('heartbeat')->invokeArgs($this->manager, []);

        $this->assertFileExists($file);
        $this->assertLessThanOrEqual(2, time() - filemtime($file));
    }

    public function testHeartbeatNeverThrows()
    {
        $file = sys_get_temp_dir().'/manager-alive';
        @unlink($file);
        mkdir($file);

        try {
            self::getMethod('heartbeat')->invokeArgs($this->manager, []);
            $this->addToAssertionCount(1);
        } finally {
            @rmdir($file);
        }
    }

    protected static function getProperty($name): ReflectionProperty
    {
        $class = new ReflectionClass(WorkerManager::class);
        $property = $class->getProperty($name);
        $property->setAccessible(true);

        return $property;
    }

    protected static function getMethod($name): ReflectionMethod
    {
        $class = new ReflectionClass(WorkerManager::class);
        $method = $class->getMethod($name);
        $method->setAccessible(true);

        return $method;
    }
}
