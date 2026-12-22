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
use Psr\Log\LoggerInterface;
use TaskScheduler\Exception\InvalidArgumentException;
use TaskScheduler\Exception\JobNotFoundException;
use TaskScheduler\Exception\LogicException;
use TaskScheduler\JobInterface;
use TaskScheduler\Process;
use TaskScheduler\Scheduler;

class SchedulerTest extends MongoTestCase
{
    protected $scheduler;

    public function setUp(): void
    {
        parent::setUp();
        $this->scheduler = new Scheduler($this->mongodb, $this->createMock(LoggerInterface::class));
    }

    public function testAddJob()
    {
        $job = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $this->assertInstanceOf(Process::class, $job);
    }

    public function testNewJob()
    {
        $job = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $this->assertSame($job->getStatus(), JobInterface::STATUS_WAITING);
        $this->assertSame($job->getClass(), 'test');
        $this->assertSame(['foo' => 'bar'], $job->getData());
        $this->assertInstanceOf(ObjectId::class, $job->getId());
    }

    public function testAddJobWithCustomIdInvalidValue()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->scheduler->addJob('test', ['foo' => 'bar'], [
            Scheduler::OPTION_ID => 'foobar',
        ]);
    }

    public function testAddJobWithCustomId()
    {
        $id = new ObjectId();
        $job = $this->scheduler->addJob('test', ['foo' => 'bar'], [
            Scheduler::OPTION_ID => $id,
        ]);

        // ObjectIds are value objects, the loaded job holds another instance
        $this->assertEquals($id, $job->getId());
    }

    public function testAddJobWithCustomIdAlreadyExists()
    {
        $this->expectException(\Exception::class);
        $id = new ObjectId();
        $this->scheduler->addJob('test', ['foo' => 'bar'], [
            Scheduler::OPTION_ID => $id,
        ]);

        $this->scheduler->addJob('test', ['foo' => 'bar'], [
            Scheduler::OPTION_ID => $id,
        ]);
    }

    public function testFlush()
    {
        $this->expectException(JobNotFoundException::class);
        $job = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $this->scheduler->flush();
        $this->scheduler->getJob($job->getId());
    }

    public function testNewJobTimestamps()
    {
        $ts = new UTCDateTime();
        $job = $this->scheduler->addJob('test', ['foo' => 'bar'])->toArray();
        $this->assertTrue($job['created'] >= $ts);
        $this->assertEquals(null, $job['started']);
        $this->assertEquals(null, $job['ended']);
    }

    public function testGetJob()
    {
        $job_add = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $job_get = $this->scheduler->getJob($job_add->getId());
        $this->assertInstanceOf(Process::class, $job_get);
        $this->assertEquals($job_add->getId(), $job_get->getId());
    }

    public function testGetJobs()
    {
        $job = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $jobs = $this->scheduler->getJobs();
        $jobs = iterator_to_array($jobs);
        $this->assertEquals($jobs[0]->getId(), $job->getId());
        $this->assertInstanceOf(Process::class, $jobs[0]);
    }

    public function testGetClosedJobsWhenNoClosedJobsExist()
    {
        $this->scheduler->addJob('test', ['foo' => 'bar']);
        $jobs = $this->scheduler->getJobs(['status' => JobInterface::STATUS_DONE]);
        $this->assertSame(0, count(iterator_to_array($jobs)));
    }

    public function testGetInexistingJob()
    {
        $this->expectException(JobNotFoundException::class);
        $this->scheduler->getJob(new ObjectId());
    }

    public function testCancelJob()
    {
        $job = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $this->scheduler->cancelJob($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_CANCELED, $job->getStatus());
    }

    public function testCancelJobNotFound()
    {
        $this->expectException(JobNotFoundException::class);
        $this->scheduler->cancelJob(new ObjectId());
    }

    public function testCancelCanceledJob()
    {
        $job = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $this->scheduler->cancelJob($job->getId());
        $this->scheduler->cancelJob($job->getId());
        $job = $this->scheduler->getJob($job->getId());
        $this->assertSame(JobInterface::STATUS_CANCELED, $job->getStatus());
    }

    public function testAddJobAdvanced()
    {
        $job = $this->scheduler->addJob('test', ['foo' => 'bar'], [
            Scheduler::OPTION_RETRY => 10,
            Scheduler::OPTION_INTERVAL => 60,
            Scheduler::OPTION_RETRY_INTERVAL => 10,
        ])->getOptions();

        $this->assertSame(10, $job[Scheduler::OPTION_RETRY]);
        $this->assertSame(60, $job[Scheduler::OPTION_INTERVAL]);
        $this->assertSame(10, $job[Scheduler::OPTION_RETRY_INTERVAL]);
    }

    public function testAddJobAdvancedInvalidValue()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->scheduler->addJob('test', ['foo' => 'bar'], [
            Scheduler::OPTION_RETRY => '10',
            Scheduler::OPTION_INTERVAL => 60,
            Scheduler::OPTION_RETRY_INTERVAL => 10,
        ]);
    }

    public function testAddJobAdvancedInvalidOption()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->scheduler->addJob('test', ['foo' => 'bar'], [
            'foobar' => 1,
        ]);
    }

    public function testAddJobOnlyOnce()
    {
        $data = uniqid();
        $first = $this->scheduler->addJobOnce('test', $data);
        $seccond = $this->scheduler->addJobOnce('test', $data);
        $this->assertEquals($first->getId(), $seccond->getId());
        $this->assertSame(JobInterface::STATUS_WAITING, $this->scheduler->getJob($seccond->getId())->getStatus());
        $jobs = $this->scheduler->getJobs();
        $this->assertSame(1, count(iterator_to_array($jobs)));
    }

    public function testAddJobOnlyOnceRescheduleIfOptionsChange()
    {
        $data = uniqid();
        $first = $this->scheduler->addJobOnce('test', $data, [
            Scheduler::OPTION_INTERVAL => 1,
        ]);

        $second = $this->scheduler->addJobOnce('test', $data, [
            Scheduler::OPTION_INTERVAL => 2,
        ]);

        $this->assertNotEquals($first->getId(), $second->getId());

        $this->assertSame(JobInterface::STATUS_CANCELED, $this->scheduler->getJob($first->getId())->getStatus());
        $jobs = $this->scheduler->getJobs();
        $this->assertSame(1, count(iterator_to_array($jobs)));
    }

    public function testAddJobOnlyOnceNotRescheduleIfOptionsChangeOnlyCompareSubmited()
    {
        $data = uniqid();
        $first = $this->scheduler->addJobOnce('test', $data, [
            Scheduler::OPTION_INTERVAL => 1,
            Scheduler::OPTION_AT => time() + 3600,
        ]);

        $second = $this->scheduler->addJobOnce('test', $data, [
            Scheduler::OPTION_INTERVAL => 1,
        ]);

        $this->assertEquals($first->getId(), $second->getId());
    }

    public function testUpdateJobProgressTooLow()
    {
        $this->expectException(LogicException::class);
        $job = $this->createMock(JobInterface::class);
        $this->scheduler->updateJobProgress($job, -0.1);
    }

    public function testUpdateJobProgress()
    {
        $process = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $job = $this->createMock(JobInterface::class);
        $job->method('getId')->willReturn($process->getId());

        $this->scheduler->updateJobProgress($job, 50.5);
        $process = $this->scheduler->getJob($process->getId());
        $this->assertSame(50.5, $process->getProgress());
    }

    public function testUpdateJobProgressRateLimit()
    {
        $process = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $job = $this->createMock(JobInterface::class);
        $job->method('getId')->willReturn($process->getId());

        $this->scheduler->updateJobProgress($job, 50.5);
        $this->scheduler->updateJobProgress($job, 50.6);
        $process = $this->scheduler->getJob($process->getId());
        $this->assertSame(50.5, $process->getProgress());
    }

    public function testUpdateJobProgressNoRateLimit()
    {
        $this->scheduler->setOptions([
            Scheduler::OPTION_PROGRESS_RATE_LIMIT => 0,
        ]);

        $process = $this->scheduler->addJob('test', ['foo' => 'bar']);
        $job = $this->createMock(JobInterface::class);
        $job->method('getId')->willReturn($process->getId());

        $this->scheduler->updateJobProgress($job, 50.5);
        $this->scheduler->updateJobProgress($job, 50.6);
        $process = $this->scheduler->getJob($process->getId());
        $this->assertSame(50.6, $process->getProgress());
    }

    public function testAddOnceDifferentData()
    {
        $first = $this->scheduler->addJobOnce('test', 'foo');
        $second = $this->scheduler->addJobOnce('test', 'bar');
        $this->assertNotEquals($first->getId(), $second->getId());
        $this->assertSame(JobInterface::STATUS_WAITING, $this->scheduler->getJob($first->getId())->getStatus());
        $this->assertSame(JobInterface::STATUS_WAITING, $this->scheduler->getJob($second->getId())->getStatus());
        $jobs = $this->scheduler->getJobs();
        $this->assertSame(2, count(iterator_to_array($jobs)));
    }

    public function testAddOnceIgnoreData()
    {
        $first = $this->scheduler->addJobOnce('test', 'foo', [
            Scheduler::OPTION_IGNORE_DATA => true,
        ]);

        $second = $this->scheduler->addJobOnce('test', 'bar', [
            Scheduler::OPTION_IGNORE_DATA => true,
        ]);

        $this->assertNotEquals($first->getId(), $second->getId());

        $this->assertSame(JobInterface::STATUS_CANCELED, $this->scheduler->getJob($first->getId())->getStatus());
        $this->assertSame(JobInterface::STATUS_WAITING, $this->scheduler->getJob($second->getId())->getStatus());
        $jobs = $this->scheduler->getJobs();
        $this->assertSame(1, count(iterator_to_array($jobs)));
    }

    public function testAddJobWithIgnoreDataInvalidValue()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->scheduler->addJob('test', ['foo' => 'bar'], [
            Scheduler::OPTION_IGNORE_DATA => 'foobar',
        ]);
    }

    public function testInitChangeDefaultJobOptions()
    {
        $scheduler = new Scheduler($this->mongodb, $this->createMock(LoggerInterface::class), [
            'default_retry' => 1,
            'default_at' => 1000000,
            'default_retry_interval' => 1,
            'default_interval_reference' => 'start',
            'default_interval' => 300,
            'default_timeout' => 1,
        ]);

        $job = $scheduler->addJob('test', ['foo' => 'bar'])->getOptions();
        $this->assertSame(1, $job['retry']);
        $this->assertSame(1000000, $job['at']);
        $this->assertSame(1, $job['retry_interval']);
        $this->assertSame('start', $job['interval_reference']);
        $this->assertSame(300, $job['interval']);
        $this->assertSame(1, $job['timeout']);
    }

    public function testChangeDefaultJobOptions()
    {
        $this->scheduler->setOptions([
            'default_retry' => 1,
            'default_at' => 1000000,
            'default_retry_interval' => 1,
            'default_interval' => 300,
        ]);

        $job = $this->scheduler->addJob('test', ['foo' => 'bar'])->getOptions();
        $this->assertSame(1, $job['retry']);
        $this->assertSame(1000000, $job['at']);
        $this->assertSame(1, $job['retry_interval']);
        $this->assertSame(300, $job['interval']);
    }

    public function testChangeQueueOptions()
    {
        $this->scheduler->setOptions([
            'job_queue' => 'foo',
            'progress_rate_limit' => 500,
            'orphaned_rate_limit' => 100,
        ]);

        $this->assertSame('foo', $this->scheduler->getJobQueue());
        $this->assertSame(500, $this->scheduler->getProgressRateLimit());
        $this->assertSame(100, $this->scheduler->getOrphanedRateLimit());
    }

    public function testChangeInvalidOption()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->scheduler->setOptions([
            'foo' => 'bar',
        ]);
    }

    public function testListen()
    {
        $scheduler = $this->getMockBuilder(Scheduler::class)
            ->setConstructorArgs([$this->mongodb, $this->createMock(LoggerInterface::class)])
            ->onlyMethods(['loop'])
            ->getMock();

        $job = $scheduler->addJob('test', 'foobar');
        $collection = $this->mongodb->{$scheduler->getJobQueue()};

        // A change stream only reports changes made after it was opened, therefore the job
        // is changed from within the (mocked) loop. The iteration limit prevents a hanging
        // test if the event never arrives (each iteration waits at most maxAwaitTimeMS).
        $iterations = 0;
        $scheduler->method('loop')->willReturnCallback(
            function () use (&$iterations, $collection, $job) {
                if (0 === $iterations) {
                    $collection->updateOne(
                        ['_id' => $job->getId()],
                        ['$set' => ['progress' => 1.0]]
                    );
                }

                return ++$iterations <= 20;
            }
        );

        $called = null;
        $scheduler->listen(function (Process $process) use (&$called) {
            $called = $process;

            return true;
        }, ['fullDocument._id' => $job->getId()]);

        $this->assertInstanceOf(Process::class, $called);
        $this->assertEquals($job->getId(), $called->getId());
    }
}
