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
use MongoDB\BSON\UTCDateTime;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use TaskScheduler\AbstractJob;
use TaskScheduler\Exception\InvalidJobException;
use TaskScheduler\JobInterface;
use TaskScheduler\Scheduler;
use TaskScheduler\Testsuite\Mock\ErrorJobMock;
use TaskScheduler\Testsuite\Mock\SuccessJobMock;
use TaskScheduler\Worker;

class WorkerTest extends MongoTestCase
{
    protected $worker;
    protected $scheduler;
    protected $called = 0;

    public function setUp(): void
    {
        parent::setUp();

        // Scheduler::waitFor() (Process::wait()) loops until the job is done. Limit the loop,
        // a job which never finishes must fail the test instead of blocking the whole run
        // (each iteration waits at most maxAwaitTimeMS = 1s for a change stream event).
        $this->scheduler = $this->getMockBuilder(Scheduler::class)
            ->setConstructorArgs([$this->mongodb, $this->createTestLogger()])
            ->onlyMethods(['loop'])
            ->getMock();
        $schedulerLoops = 0;
        $this->scheduler->method('loop')->willReturnCallback(function () use (&$schedulerLoops) {
            return ++$schedulerLoops <= 30;
        });

        $called = &$this->called;
        $this->worker = $this->getMockBuilder(Worker::class)
            ->setConstructorArgs([new ObjectId(), $this->scheduler, $this->mongodb, $this->createTestLogger()])
            ->onlyMethods(['loop', 'exit'])
            ->getMock();
        $this->worker->method('loop')
            ->willReturnCallback(function () use (&$called) {
                if (0 === $called) {
                    ++$called;

                    return true;
                }

                return false;
            });
        $this->worker->method('exit')
            ->willReturn(true);
    }

    public function testStartWorkerNoJob()
    {
        // Without any job the worker waits on the change stream until loop() ends it.
        $this->worker->processAll();

        $this->assertSame([], self::getProperty('queue')->getValue($this->worker));
        $this->assertCount(0, iterator_to_array($this->scheduler->getJobs()));
    }

    public function testStartWorkerOneSuccessJob()
    {
        $start = new UTCDateTime();
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar']);
        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_DONE, $job->getStatus());
        $this->assertTrue($job->toArray()['ended'] >= $start);
    }

    public function testStartWorkerOneErrorJob()
    {
        $start = new UTCDateTime();
        $job = $this->scheduler->addJob(ErrorJobMock::class, ['foo' => 'bar']);
        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_FAILED, $job->getStatus());
        $this->assertTrue($job->toArray()['ended'] >= $start);
    }

    public function testExecuteJobInvalidJobClass()
    {
        $this->expectException(InvalidJobException::class);
        $job = $this->scheduler->addJob('test', ['foo' => 'bar'])->toArray();
        $method = self::getMethod('executeJob');
        $method->invokeArgs($this->worker, [$job]);
    }

    public function testEventHandler()
    {
        $called1 = false;
        $this->scheduler->on('waiting', function ($e, $p) use (&$called1) {
            $this->assertSame(JobInterface::STATUS_WAITING, $p->getStatus());
            $called1 = true;
        });

        $called2 = false;
        $this->scheduler->on('processing', function ($e, $p) use (&$called2) {
            $this->assertSame(JobInterface::STATUS_PROCESSING, $p->getStatus());
            $called2 = true;
        });

        $called3 = false;
        $this->scheduler->on('done', function ($e, $p) use (&$called3) {
            $this->assertSame(JobInterface::STATUS_DONE, $p->getStatus());
            $called3 = true;
        });

        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar']);
        $this->worker->processOne($job->getId());
        $job->wait();
        $this->assertTrue($called1);
        $this->assertTrue($called2);
        $this->assertTrue($called3);
    }

    public function testEventHandlerPostponed()
    {
        $called1 = false;
        $this->scheduler->on('waiting', function ($e, $p) use (&$called1) {
            $this->assertSame(JobInterface::STATUS_WAITING, $p->getStatus());
            $called1 = true;
        });

        $called2 = false;
        $this->scheduler->on('postponed', function ($e, $p) use (&$called2) {
            $this->assertSame(JobInterface::STATUS_POSTPONED, $p->getStatus());
            $called2 = true;
        });

        $called3 = false;
        $this->scheduler->on('processing', function ($e, $p) use (&$called3) {
            $this->assertSame(JobInterface::STATUS_PROCESSING, $p->getStatus());
            $called3 = true;
        });

        $called4 = false;
        $this->scheduler->on('done', function ($e, $p) use (&$called4) {
            $this->assertSame(JobInterface::STATUS_DONE, $p->getStatus());
            $called4 = true;
        });

        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_AT => time() + 10,
        ]);

        $this->worker->processAll();
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_POSTPONED, $job->getStatus());

        //hook into the protected queue and reduce the time to wait
        $jobs_property = self::getProperty('queue');
        $jobs = $jobs_property->getValue($this->worker);
        $jobs[key($jobs)]['options']['at'] = time() - 15;
        $jobs_property->setValue($this->worker, $jobs);

        $this->called = 0;
        $this->worker->processAll();
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_DONE, $job->getStatus());

        $this->assertTrue($called1);
        $this->assertTrue($called2);
        $this->assertTrue($called3);
        $this->assertTrue($called4);
    }

    public function testExecuteSuccessfulJobWaitFor()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar']);
        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processOne($job->getId());
        $job->wait();
        $this->assertSame(JobInterface::STATUS_DONE, $job->getStatus());
    }

    public function testExecuteErrorJobWaitFor()
    {
        $job = $this->scheduler->addJob(ErrorJobMock::class, ['foo' => 'bar']);
        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processOne($job->getId());
        $job->wait();
        $this->assertSame(JobInterface::STATUS_FAILED, $job->getStatus());
    }

    public function testStartWorkerPostponedJob()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_AT => time() + 1,
        ]);

        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_POSTPONED, $job->getStatus());
    }

    public function testStartWorkerExecutePostponedJob()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_AT => time() + 10,
        ]);

        $this->worker->processAll();
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_POSTPONED, $job->getStatus());

        //hook into the protected queue and reduce the time to wait
        $jobs_property = self::getProperty('queue');
        $jobs = $jobs_property->getValue($this->worker);
        $jobs[key($jobs)]['options']['at'] = time() - 15;
        $jobs_property->setValue($this->worker, $jobs);

        $this->called = 0;
        $this->worker->processAll();
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_DONE, $job->getStatus());
    }

    public function testStartWorkerExecutePostponedOverwrittenJob()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_AT => time() + 1,
        ]);

        $this->worker->processAll();
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_POSTPONED, $job->getStatus());
        $this->mongodb->selectCollection('taskscheduler.jobs')->deleteMany([]);

        //hook into the protected queue and reduce the time to wait
        $jobs_property = self::getProperty('queue');
        $jobs = $jobs_property->getValue($this->worker);
        $jobs[key($jobs)]['options']['at'] = time() - 15;
        $jobs_property->setValue($this->worker, $jobs);

        $this->called = 0;
        $this->worker->processAll();
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_DONE, $job->getStatus());
    }

    public function testSetProgressTo100AfterFinish()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar']);
        $job = (new SuccessJobMock())->setId($job->getId());

        $this->scheduler->updateJobProgress($job, 50.1);
        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame($job->getProgress(), 100.0);
    }

    public function testStartWorkerPostponedJobFromPast()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_AT => time() - 1,
        ]);

        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_DONE, $job->getStatus());
    }

    public function testRescheduleLocalQueuedJobAfterTimeout()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_AT => time() + 1,
        ]);

        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->worker->timeout();
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_POSTPONED, $job->getStatus());
    }

    public function testRescheduleLocalQueuedJobWithTheSameIdIfJobWasOverwrittenInQueue()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_AT => time() + 1,
        ]);

        $this->worker->processAll();
        $this->worker->processAll();
        $this->mongodb->selectCollection('taskscheduler.jobs')->deleteOne(['_id' => $job->getId()]);
        $this->worker->cleanup();
        $new = $this->scheduler->getJob($job->getId());
        // BSON values are loaded as new instances, compare by value
        $this->assertEquals($new->getId(), $job->getId());
        $this->assertEquals($new->toArray()['created'], $job->toArray()['created']);
        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $newOptions = $new->toArray()['options'];
        $this->assertSame($newOptions['at'], $job->getOptions()['at']);
    }

    public function testUpdateJob()
    {
        $job = $this->scheduler->addJob('test', ['foo' => 'bar'])->toArray();
        $method = self::getMethod('updateJob');
        $method->invokeArgs($this->worker, [$job, JobInterface::STATUS_PROCESSING]);
        $job = $this->scheduler->getJob($job['_id']);
        $this->assertSame(JobInterface::STATUS_PROCESSING, $job->getStatus());
    }

    public function testTimeoutNoRunningJob()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_TIMEOUT => 10,
        ])->toArray();

        $this->assertSame(null, $this->worker->timeout());
        $this->assertCount(1, iterator_to_array($this->scheduler->getJobs()));
    }

    public function testTimeoutJob()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_TIMEOUT => 10,
        ])->toArray();

        $current = self::getProperty('current_job');
        $current->setValue($this->worker, $job);
        $called = false;

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () use (&$called) {
            $called = true;
        });

        $this->worker->timeout();

        $this->assertTrue($called);
        $job = $this->scheduler->getJob($job['_id']);
        $this->assertSame(JobInterface::STATUS_TIMEOUT, $job->getStatus());
    }

    public function testTimeoutJobWithIntervalAndNoRetriesDoesNotReschedule()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_TIMEOUT => 10,
            Scheduler::OPTION_INTERVAL => 10,
            Scheduler::OPTION_RETRY => 0,
        ])->toArray();

        $current = self::getProperty('current_job');
        $current->setValue($this->worker, $job);

        $this->assertNull($this->worker->timeout());
        // getJobs() returns only active jobs; the timed-out original is excluded.
        // With retry = 0, no replacement job should be scheduled.
        $this->assertCount(0, iterator_to_array($this->scheduler->getJobs()));
        $this->assertSame(
            JobInterface::STATUS_TIMEOUT,
            $this->scheduler->getJob($job['_id'])->getStatus()
        );
    }

    public function testChildTimeoutOnlyMarksChildAsTimeout(): void
    {
        $parent = $this->scheduler->addJob(
            SuccessJobMock::class,
            ['foo' => 'parent'],
            [Scheduler::OPTION_RETRY => 0]
        )->toArray();

        $child = $this->scheduler->addJob(
            SuccessJobMock::class,
            ['foo' => 'first-child', 'parent' => $parent['_id']],
            [Scheduler::OPTION_RETRY => 0]
        )->toArray();

        $sibling = $this->scheduler->addJob(
            SuccessJobMock::class,
            ['foo' => 'remaining-child', 'parent' => $parent['_id']],
            [Scheduler::OPTION_RETRY => 0]
        )->toArray();

        $collection = $this->mongodb->{$this->scheduler->getJobQueue()};
        $collection->updateOne(
            ['_id' => $parent['_id']],
            ['$set' => ['status' => JobInterface::STATUS_PROCESSING]]
        );
        $collection->updateOne(
            ['_id' => $child['_id']],
            ['$set' => ['status' => JobInterface::STATUS_PROCESSING]]
        );

        // Simulate the first child timing out while the parent is still active.
        $current = self::getProperty('current_job');
        $child['status'] = JobInterface::STATUS_PROCESSING;
        $current->setValue($this->worker, $child);

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function (): void {
            // Prevent the unit test process from terminating when timeout()
            // requests that the worker exits.
        });

        $this->assertNull($this->worker->timeout());
        $this->assertSame(
            JobInterface::STATUS_TIMEOUT,
            $this->scheduler->getJob($child['_id'])->getStatus()
        );
        $this->assertSame(
            JobInterface::STATUS_PROCESSING,
            $this->scheduler->getJob($parent['_id'])->getStatus()
        );
        $this->assertSame(
            JobInterface::STATUS_WAITING,
            $this->scheduler->getJob($sibling['_id'])->getStatus()
        );
    }

    public function testParentWithChildrenIgnoresItsOwnTimeout(): void
    {
        $parent = $this->scheduler->addJob(
            SuccessJobMock::class,
            ['foo' => 'parent'],
            [Scheduler::OPTION_RETRY => 0]
        )->toArray();

        $child = $this->scheduler->addJob(
            SuccessJobMock::class,
            ['foo' => 'child', 'parent' => $parent['_id']],
            [Scheduler::OPTION_RETRY => 0]
        )->toArray();

        $collection = $this->mongodb->{$this->scheduler->getJobQueue()};
        $collection->updateOne(
            ['_id' => $parent['_id']],
            ['$set' => ['status' => JobInterface::STATUS_PROCESSING]]
        );

        $current = self::getProperty('current_job');
        $parent['status'] = JobInterface::STATUS_PROCESSING;
        $current->setValue($this->worker, $parent);

        $this->assertNull($this->worker->timeout());
        $this->assertSame(
            JobInterface::STATUS_PROCESSING,
            $this->scheduler->getJob($parent['_id'])->getStatus()
        );
        $this->assertSame(
            JobInterface::STATUS_WAITING,
            $this->scheduler->getJob($child['_id'])->getStatus()
        );
    }

    public function testTimeoutJobWithRetry()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_TIMEOUT => 10,
            Scheduler::OPTION_RETRY => 2,
        ])->toArray();

        $current = self::getProperty('current_job');
        $current->setValue($this->worker, $job);
        $new = $this->worker->timeout();
        $new = $this->scheduler->getJob($new);
        $this->assertSame(1, $new->getOptions()['retry']);
        $this->assertNotEquals($job['_id'], $new->getId());
    }

    public function testProcessErrorJobRetry()
    {
        $job = $this->scheduler->addJob(ErrorJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_RETRY => 1,
        ]);

        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_FAILED, $job->getStatus());
        $retry_job = iterator_to_array($this->scheduler->getJobs())[0];
        $this->assertSame(JobInterface::STATUS_WAITING, $retry_job->getStatus());
        $this->assertSame(0, $retry_job->getOptions()['retry']);
        $this->assertEquals($retry_job->getOptions()['at'], time() + 300);
    }

    public function testDoesNotRetryWhenOrphanRecoveryAlreadyFailedTheJob(): void
    {
        $job = $this->scheduler->addJob(
            ErrorJobMock::class,
            ['foo' => 'bar'],
            [Scheduler::OPTION_RETRY => 1]
        )->toArray();

        // The queue's orphan scanner may mark the root FAILED while its worker
        // is still unwinding checkChildJobs(). Keep the worker's stale snapshot
        // but persist the terminal state before it enters the failure handler.
        $this->mongodb->{$this->scheduler->getJobQueue()}->updateOne(
            ['_id' => $job['_id']],
            ['$set' => ['status' => JobInterface::STATUS_FAILED]]
        );

        $method = self::getMethod('processJob');
        $method->invoke($this->worker, $job);

        $this->assertCount(
            0,
            iterator_to_array($this->scheduler->getJobs())
        );
    }

    public function testProcessErrorJobRetryStopOnNull()
    {
        $job = $this->scheduler->addJob(ErrorJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_RETRY => 2,
            Scheduler::OPTION_RETRY_INTERVAL => 0,
        ]);

        $this->worker->processOne($job->getId());
        $jobs = iterator_to_array($this->scheduler->getJobs());
        $this->assertCount(1, $jobs);
        $retryJob = reset($jobs);
        $this->assertSame(1, $retryJob->getOptions()['retry']);
        $this->worker->processOne($retryJob->getId());
        $jobs = iterator_to_array($this->scheduler->getJobs());
        $this->assertCount(1, $jobs);
        $retryJob = reset($jobs);
        $this->assertSame(0, $retryJob->getOptions()['retry']);
        $this->worker->processOne($retryJob->getId());
        $this->assertCount(0, iterator_to_array($this->scheduler->getJobs()));
    }

    public function testProcessEndlessRetry()
    {
        $job = $this->scheduler->addJob(ErrorJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_RETRY => -1,
            Scheduler::OPTION_RETRY_INTERVAL => 0,
        ]);

        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processAll();
        $new_job = iterator_to_array($this->scheduler->getJobs())[0];
        // ObjectId instances are always different objects, compare the values
        $this->assertNotSame((string) $job->getId(), (string) $new_job->getId());
        $this->called = 0;
        $this->worker->processAll();
        $retry_job = iterator_to_array($this->scheduler->getJobs())[0];
        $this->assertNotSame((string) $new_job->getId(), (string) $retry_job->getId());
        $this->called = 0;
        $this->worker->processAll();
        $last_job = iterator_to_array($this->scheduler->getJobs())[0];
        $this->assertNotSame((string) $retry_job->getId(), (string) $last_job->getId());
    }

    public function testProcessErrorJobRetryLowInterval()
    {
        $job = $this->scheduler->addJob(ErrorJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_RETRY => 1,
            Scheduler::OPTION_RETRY_INTERVAL => 10,
        ]);

        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_FAILED, $job->getStatus());
        $retry_job = iterator_to_array($this->scheduler->getJobs())[0];
        $this->assertEquals($retry_job->getOptions()['at'], time() + 10);
    }

    public function testProcessJobInterval()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_INTERVAL => 100,
        ]);

        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_DONE, $job->getStatus());
        $interval_job = iterator_to_array($this->scheduler->getJobs())[0];
        $this->assertSame(JobInterface::STATUS_WAITING, $interval_job->getStatus());
        $this->assertSame(100, $interval_job->getOptions()['interval']);
        $this->assertTrue($interval_job->getOptions()['at'] > time());
    }

    public function testSuccessfulIntervalJobResetsRetryCountFromJobData()
    {
        // Simulate a retry job after one failed attempt: the current retry
        // counter is 1, while data.options.retry retains the configured value 2.
        $job = $this->scheduler->addJob(SuccessJobMock::class, [
            'foo' => 'bar',
            'options' => [Scheduler::OPTION_RETRY => 2],
        ], [
            Scheduler::OPTION_RETRY => 1,
            Scheduler::OPTION_INTERVAL => 100,
        ]);

        $this->worker->processOne($job->getId());

        $scheduledJobs = iterator_to_array($this->scheduler->getJobs());
        $this->assertCount(1, $scheduledJobs);
        $nextJob = reset($scheduledJobs);
        $this->assertSame(2, $nextJob->getOptions()[Scheduler::OPTION_RETRY]);
        $this->assertArrayNotHasKey('retry_original', $nextJob->getOptions());
    }

    public function testProcessJobIntervalReferenceStart()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_INTERVAL => 100,
            Scheduler::OPTION_INTERVAL_REFERENCE => 'start',
        ]);

        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_DONE, $job->getStatus());
        $interval_job = iterator_to_array($this->scheduler->getJobs())[0];
        $this->assertSame(JobInterface::STATUS_WAITING, $interval_job->getStatus());
        $this->assertSame('start', $interval_job->getOptions()['interval_reference']);
    }

    public function testProcessJobIntervalReferenceEnd()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_INTERVAL => 100,
            Scheduler::OPTION_INTERVAL_REFERENCE => 'end',
        ]);

        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_DONE, $job->getStatus());
        $interval_job = iterator_to_array($this->scheduler->getJobs())[0];
        $this->assertSame(JobInterface::STATUS_WAITING, $interval_job->getStatus());
        $this->assertSame('end', $interval_job->getOptions()['interval_reference']);
    }

    public function testProcessEndlessInterval()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar'], [
            Scheduler::OPTION_INTERVAL => -1,
        ]);

        $this->assertSame(JobInterface::STATUS_WAITING, $job->getStatus());
        $this->worker->processAll();
        $new_job = iterator_to_array($this->scheduler->getJobs())[0];
        // ObjectId instances are always different objects, compare the values
        $this->assertNotSame((string) $job->getId(), (string) $new_job->getId());
        $this->called = 0;
        $this->worker->processAll();
        $retry_job = iterator_to_array($this->scheduler->getJobs())[0];
        $this->assertNotSame((string) $new_job->getId(), (string) $retry_job->getId());
        $this->called = 0;
        $this->worker->processAll();
        $last_job = iterator_to_array($this->scheduler->getJobs())[0];
        $this->assertNotSame((string) $retry_job->getId(), (string) $last_job->getId());
    }

    public function testCollectJob()
    {
        $job = $this->scheduler->addJob('test', ['foo' => 'bar'])->toArray();

        $start = new UTCDateTime();
        $method = self::getMethod('collectJob');
        $result = $method->invokeArgs($this->worker, [$job, JobInterface::STATUS_PROCESSING, JobInterface::STATUS_WAITING]);
        $this->assertTrue($result);
        $job = $this->scheduler->getJob($job['_id']);
        $this->assertSame(JobInterface::STATUS_PROCESSING, $job->getStatus());
        $this->assertTrue($job->toArray()['started'] >= $start);
    }

    public function testCollectAlreadyCollectedJob()
    {
        $job = $this->scheduler->addJob('test', ['foo' => 'bar'])->toArray();
        $method = self::getMethod('collectJob');
        $method->invokeArgs($this->worker, [$job, JobInterface::STATUS_PROCESSING, JobInterface::STATUS_WAITING]);
        $result = $method->invokeArgs($this->worker, [$job, JobInterface::STATUS_PROCESSING, JobInterface::STATUS_WAITING]);

        $this->assertFalse($result);
    }

    public function testExecuteViaContainer()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'bar']);
        $worker = $this->getWorker();
        $worker->processOne($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_DONE, $job->getStatus());
    }

    public function testSignalHandlerAttached()
    {
        $method = self::getMethod('catchSignal');
        $method->invokeArgs($this->worker, []);
        $this->assertSame(pcntl_signal_get_handler(SIGTERM)[1], 'cleanup');
        $this->assertSame(pcntl_signal_get_handler(SIGINT)[1], 'cleanup');
    }

    public function testCleanupViaSigtermNoJob()
    {
        $result = $this->worker->cleanup();
        $this->assertNull($result);
    }

    public function testCleanupViaSigtermScheduleJob()
    {
        $job = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $property = self::getProperty('current_job');
        $property->setValue($this->worker, $job->toArray());
        $new = $this->worker->cleanup();

        $this->assertInstanceOf(ObjectId::class, $new);
        $this->assertNotEquals($job->getId(), $new);
    }

    public function testPollStaleJobsProcessesWaitingJobWhichWasNotPickedUp()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'stale']);
        $this->makeJobOld($job->getId());

        self::getMethod('pollStaleJobs')->invokeArgs($this->worker, [$this->jobCollection()]);

        $this->assertSame(JobInterface::STATUS_DONE, $this->scheduler->getJob($job->getId())->getStatus());
    }

    public function testPollStaleJobsIgnoresFreshWaitingJob()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'fresh']);

        self::getMethod('pollStaleJobs')->invokeArgs($this->worker, [$this->jobCollection()]);

        $this->assertSame(JobInterface::STATUS_WAITING, $this->scheduler->getJob($job->getId())->getStatus());
    }

    public function testPollStaleJobsIgnoresForceSpawnJob()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'spawn'], [
            Scheduler::OPTION_FORCE_SPAWN => true,
        ]);
        $this->makeJobOld($job->getId());

        self::getMethod('pollStaleJobs')->invokeArgs($this->worker, [$this->jobCollection()]);

        $this->assertSame(JobInterface::STATUS_WAITING, $this->scheduler->getJob($job->getId())->getStatus());
    }

    public function testPollStaleJobsIgnoresJobAssignedToAWorker()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'assigned']);
        $this->makeJobOld($job->getId());
        $this->jobCollection()->updateOne(['_id' => $job->getId()], ['$set' => ['worker' => new ObjectId()]]);

        self::getMethod('pollStaleJobs')->invokeArgs($this->worker, [$this->jobCollection()]);

        $this->assertSame(JobInterface::STATUS_WAITING, $this->scheduler->getJob($job->getId())->getStatus());
    }

    public function testPollStaleJobsQueuesOverduePostponedJobLocally()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'postponed']);
        $this->jobCollection()->updateOne(['_id' => $job->getId()], ['$set' => [
            'status' => JobInterface::STATUS_POSTPONED,
            'options.at' => time() - 100,
        ]]);

        self::getMethod('pollStaleJobs')->invokeArgs($this->worker, [$this->jobCollection()]);

        $this->assertArrayHasKey((string) $job->getId(), self::getProperty('queue')->getValue($this->worker));
    }

    public function testPollStaleJobsIgnoresPostponedJobWhichIsNotOverdue()
    {
        $job = $this->scheduler->addJob(SuccessJobMock::class, ['foo' => 'postponed']);
        $this->jobCollection()->updateOne(['_id' => $job->getId()], ['$set' => [
            'status' => JobInterface::STATUS_POSTPONED,
            'options.at' => time() + 100,
        ]]);

        self::getMethod('pollStaleJobs')->invokeArgs($this->worker, [$this->jobCollection()]);

        $this->assertArrayNotHasKey((string) $job->getId(), self::getProperty('queue')->getValue($this->worker));
    }

    /**
     * The worker manager kills the worker as soon as FAILED/TIMEOUT is published, therefore
     * the notification must be finished while the job is still processing.
     */
    public function testNotificationIsSentBeforeFailedStatusIsPublished(): void
    {
        $job = $this->createNotifyingJob(true);
        $worker = $this->createWorkerForJobInstance($job);
        $process = $this->scheduler->addJob(get_class($job), ['foo' => 'bar'], ['retry' => 1]);

        $worker->processOne($process->getId());

        $this->assertSame([[
            'status' => JobInterface::STATUS_FAILED,
            'job_status' => JobInterface::STATUS_FAILED,
            'has_ended' => true,
            'stored_status' => JobInterface::STATUS_PROCESSING,
        ]], $job->notifications);
        $this->assertSame(JobInterface::STATUS_FAILED, $this->scheduler->getJob($process->getId())->getStatus());
        // the retry is still scheduled, exactly once
        $this->assertCount(1, iterator_to_array($this->scheduler->getJobs(), false));
    }

    public function testChildJobsAreFailedBeforeFailedStatusOfParentIsPublished(): void
    {
        $job = $this->createNotifyingJob(true);
        $worker = $this->createWorkerForJobInstance($job, ['updateJob']);
        $parent = $this->scheduler->addJob(get_class($job), ['foo' => 'bar']);
        $child = $this->scheduler->addJob(SuccessJobMock::class, ['parent' => $parent->getId()]);
        $childStatus = null;

        $worker->expects($this->once())
            ->method('updateJob')
            ->with($this->anything(), JobInterface::STATUS_FAILED)
            ->willReturnCallback(function () use ($child, &$childStatus) {
                $childStatus = $this->scheduler->getJob($child->getId())->getStatus();

                return true;
            });

        $worker->processOne($parent->getId());

        $this->assertSame(JobInterface::STATUS_FAILED, $childStatus);
    }

    public function testNotificationIsSentBeforeTimeoutStatusIsPublished(): void
    {
        $job = $this->createNotifyingJob(false);
        $worker = $this->createWorkerForJobInstance($job, ['killProcess']);
        $process = $this->scheduler->addJob(get_class($job), ['foo' => 'bar']);
        self::getMethod('collectJob')->invokeArgs($worker, [$process->toArray(), JobInterface::STATUS_PROCESSING]);
        self::getProperty('current_job')->setValue($worker, $process->toArray());

        $worker->timeout();

        $this->assertCount(1, $job->notifications);
        $this->assertSame(JobInterface::STATUS_TIMEOUT, $job->notifications[0]['status']);
        $this->assertSame(JobInterface::STATUS_PROCESSING, $job->notifications[0]['stored_status']);
        $this->assertSame(JobInterface::STATUS_TIMEOUT, $this->scheduler->getJob($process->getId())->getStatus());
    }

    /**
     * Several workers (on several pods) try to claim the same job, losing a race is expected
     * and must not be logged as error.
     */
    public function testCollectJobWriteConflictIsNotAnError()
    {
        $debug = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $logger->method('debug')->willReturnCallback(function ($message) use (&$debug) {
            $debug[] = $message;
        });

        $worker = $this->getMockBuilder(Worker::class)
            ->setConstructorArgs([new ObjectId(), $this->scheduler, $this->mongodb, $logger])
            ->onlyMethods(['loop', 'exit'])
            ->getMock();

        $job = $this->scheduler->addJob('test', ['foo' => 'bar'])->toArray();

        // Another "worker" modifies the job within its own, still open transaction. The
        // transaction of collectJob() then fails with a real WriteConflict (code 112).
        $session = $this->mongodb->getManager()->startSession();
        $session->startTransaction();
        $this->jobCollection()->updateOne(
            ['_id' => $job['_id']],
            ['$set' => ['worker' => new ObjectId()]],
            ['session' => $session]
        );

        try {
            $result = self::getMethod('collectJob')->invokeArgs($worker, [$job, JobInterface::STATUS_PROCESSING, JobInterface::STATUS_WAITING]);
        } finally {
            $session->abortTransaction();
        }

        $this->assertFalse($result);
        $this->assertNotEmpty(array_filter($debug, function ($message) {
            return false !== strpos($message, 'write conflict');
        }));
    }

    public function testCollectJobOtherErrorsAreStillLoggedAsError()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('failed to collect job'), $this->anything());

        $worker = $this->buildWorkerFailingOnCommit(new \RuntimeException('something else', 1), $logger);

        $job = $this->scheduler->addJob('test', ['foo' => 'bar'])->toArray();
        $result = self::getMethod('collectJob')->invokeArgs($worker, [$job, JobInterface::STATUS_PROCESSING, JobInterface::STATUS_WAITING]);

        $this->assertFalse($result);
    }

    protected function jobCollection()
    {
        return $this->mongodb->{$this->scheduler->getJobQueue()};
    }

    protected function makeJobOld($id): void
    {
        $this->jobCollection()->updateOne(
            ['_id' => $id],
            ['$set' => ['created' => new UTCDateTime((time() - 120) * 1000)]]
        );
    }

    /**
     * Worker with a session whose commit throws the given exception.
     *
     * @return MockObject&Worker
     */
    protected function buildWorkerFailingOnCommit(\Throwable $exception, LoggerInterface $logger)
    {
        $worker = $this->getMockBuilder(Worker::class)
            ->setConstructorArgs([new ObjectId(), $this->scheduler, $this->mongodb, $logger])
            ->onlyMethods(['loop', 'exit'])
            ->getMock();

        $session = new class($exception) {
            private $exception;

            public function __construct(\Throwable $exception)
            {
                $this->exception = $exception;
            }

            public function startTransaction($options = [])
            {
            }

            public function commitTransaction()
            {
                throw $this->exception;
            }

            public function abortTransaction()
            {
            }
        };

        $handler = new class($session) {
            private $session;

            public function __construct($session)
            {
                $this->session = $session;
            }

            public function getSession()
            {
                return $this->session;
            }

            public function getOptions(): array
            {
                return [];
            }
        };

        self::getProperty('sessionHandler')->setValue($worker, $handler);

        return $worker;
    }

    protected function getWorker()
    {
        $stub_container = $this->getMockBuilder(ContainerInterface::class)
            ->getMock();
        $stub_container->expects($this->exactly(2))->method('get')
            ->willReturn(new SuccessJobMock());

        $called = 0;
        $worker = $this->getMockBuilder(Worker::class)
            ->setConstructorArgs([new ObjectId(), $this->scheduler, $this->mongodb, $this->createTestLogger(), $stub_container])
            ->onlyMethods(['loop'])
            ->getMock();
        $worker->method('loop')
            ->willReturnCallback(function () use (&$called) {
                if (0 === $called) {
                    ++$called;

                    return true;
                }

                return false;
            });

        return $worker;
    }

    protected static function getProperty($name): ReflectionProperty
    {
        $class = new ReflectionClass(Worker::class);
        $property = $class->getProperty($name);
        $property->setAccessible(true);

        return $property;
    }

    protected static function getMethod($name): ReflectionMethod
    {
        $class = new ReflectionClass(Worker::class);
        $method = $class->getMethod($name);
        $method->setAccessible(true);

        return $method;
    }

    /**
     * Job which records its notifications and the status stored in the database at that time.
     */
    private function createNotifyingJob(bool $fail): AbstractJob
    {
        return new class($this->scheduler, $fail) extends AbstractJob {
            public $notifications = [];
            private $testScheduler;
            private $fail;

            public function __construct(Scheduler $scheduler, bool $fail)
            {
                $this->testScheduler = $scheduler;
                $this->fail = $fail;
            }

            public function start(): bool
            {
                if ($this->fail) {
                    throw new \Exception('fail');
                }

                return true;
            }

            public function notification($status, $job)
            {
                $this->notifications[] = [
                    'status' => $status,
                    'job_status' => $job['status'],
                    'has_ended' => !empty($job['ended']),
                    'stored_status' => $this->testScheduler->getJob($job['_id'])->getStatus(),
                ];
            }
        };
    }

    private function createWorkerForJobInstance(AbstractJob $job, array $methods = []): Worker
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturn($job);

        return $this->getMockBuilder(Worker::class)
            ->setConstructorArgs([new ObjectId(), $this->scheduler, $this->mongodb, $this->createTestLogger(), $container])
            ->onlyMethods(array_merge(['loop', 'exit'], $methods))
            ->getMock();
    }
}
