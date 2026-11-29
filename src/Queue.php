<?php

declare(strict_types=1);

/**
 * TaskScheduler
 *
 * @author      gyselroth™  (http://www.gyselroth.com)
 * @copyright   Copryright (c) 2017-2026 gyselroth GmbH (https://gyselroth.com)
 * @license     MIT https://opensource.org/licenses/MIT
 */

namespace TaskScheduler;

use League\Event\Emitter;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Database;
use MongoDB\UpdateResult;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use TaskScheduler\Exception\InvalidArgumentException;
use TaskScheduler\Exception\SpawnForkException;

class Queue
{
    use InjectTrait;
    use EventsTrait;

    public const OPTION_ORPHANED_TIMEOUT = 'orphaned_timeout';
    public const OPTION_ENDLESS_WORKER_TIMEOUT = 'endless_worker_timeout';
    public const OPTION_WAITING_JOBS_FOR_ENDLESS_WORKER = 'waiting_jobs_for_endless_worker';
    public const OPTION_WAITING_TIME_FOR_ENDLESS_WORKER = 'waiting_time_for_endless_worker';

    protected $db;

    protected $logger;

    protected $container;

    protected $factory;

    protected $manager_pid;

    protected $queue;

    /**
     * System V message queue for events from the worker manager to the queue
     * (worker spawn/kill). Separated from the job queue so that both processes
     * never consume each other's messages and can not block each other.
     */
    protected $events;

    /**
     * Exit code of the queue process. 0 for a regular shutdown (signal), 1 if the queue
     * terminates because of an error, so that the failure is visible in Kubernetes.
     *
     * @var int
     */
    protected $exit_code = 0;

    /**
     * Seconds to wait for the worker manager (and its workers) to terminate on shutdown.
     * Must be greater than the manager's wait time and smaller than terminationGracePeriodSeconds.
     *
     * @var int
     */
    protected $shutdown_timeout = 30;

    /**
     * Maximum time in seconds a job is retried to be sent to the worker manager if the
     * systemv message queue is full.
     *
     * @var float
     */
    protected $job_send_timeout = 10;

    /**
     * Timestamp of the last heartbeat file update.
     *
     * @var int
     */
    protected $last_heartbeat = 0;

    /**
     * Timestamp of the last systemv queue fill check.
     *
     * @var int
     */
    protected $last_queue_check = 0;

    protected $scheduler;

    protected $orphaned_timeout = 30;

    protected $endless_worker_timeout = 600;

    protected $waiting_jobs_for_endless_worker = 5;

    protected $waiting_time_for_endless_worker = 900;

    protected $waiting_jobs_without_processing = false;

    protected $waiting_jobs = [];

    public function __construct(
        Scheduler $scheduler,
        Database $db,
        WorkerFactoryInterface $factory,
        LoggerInterface $logger,
        ?Emitter $emitter = null,
        array $config = [],
        ?ContainerInterface $container = null
    ) {
        $this->scheduler = $scheduler;
        $this->db = $db;
        $this->logger = $logger;
        $this->factory = $factory;
        $this->emitter = $emitter ?? new Emitter();
        $this->setOptions($config);
        $this->container = $container;
    }

    public function setOptions(array $config = []): self
    {
        foreach ($config as $option => $value) {
            switch ($option) {
                case self::OPTION_ORPHANED_TIMEOUT:
                case self::OPTION_ENDLESS_WORKER_TIMEOUT:
                case self::OPTION_WAITING_JOBS_FOR_ENDLESS_WORKER:
                case self::OPTION_WAITING_TIME_FOR_ENDLESS_WORKER:
                    if (!is_int($value) || $value < 0) {
                        throw new InvalidArgumentException($option.' needs to be a non-negative integer');
                    }

                    $this->{$option} = $value;

                    break;
                default:
                    throw new InvalidArgumentException('invalid option '.$option.' given');
            }
        }

        return $this;
    }

    public function process(): void
    {
        try {
            $key = ftok(__FILE__, 't');

            if (-1 === $key) {
                throw new SpawnForkException('failed to create System V message queue key');
            }

            $this->queue = msg_get_queue($key);

            if (false === $this->queue) {
                throw new SpawnForkException('failed to create System V message queue');
            }

            $eventsKey = ftok(__FILE__, 'e');

            if (-1 === $eventsKey) {
                throw new SpawnForkException('failed to create System V event queue key');
            }

            $this->events = msg_get_queue($eventsKey);

            if (false === $this->events) {
                throw new SpawnForkException('failed to create System V event queue');
            }

            $this->catchSignal();
            $this->initWorkerManager();
            $this->main();
        } catch (\Throwable $e) {
            $this->logger->error(
                'main() threw an exception, cleanup and exit',
                [
                    'category' => get_class($this),
                    'exception' => $e,
                ]
            );

            $this->exit_code = 1;
            $this->cleanup(SIGTERM);
        }
    }

    public function exitWorkerManager(int $sig, array $pid): void
    {
        $managerPid = isset($pid['pid'])
            ? (int) $pid['pid']
            : 0;

        $this->logger->debug(
            'fork manager ['.$managerPid.'] exit with ['.$sig.']',
            ['category' => get_class($this)]
        );

        if ($managerPid > 0) {
            pcntl_waitpid($managerPid, $status, WNOHANG | WUNTRACED);
        }

        $this->manager_pid = null;

        // The worker manager is gone, the queue can not work without it.
        $this->logger->warning(
            'worker manager ['.$managerPid.'] exited, terminate queue with exit code 1',
            ['category' => get_class($this)]
        );

        $this->exit_code = 1;
        $this->cleanup(SIGTERM);
    }

    /**
     * Exit with the exit code of the queue (overrides InjectTrait::exit(), still mockable).
     */
    protected function exit(): bool
    {
        exit($this->exit_code);
    }

    public function cleanup(int $sig): void
    {
        if (null !== $this->manager_pid && $this->manager_pid > 0) {
            $managerPid = $this->manager_pid;
            $this->manager_pid = null;

            $this->logger->debug(
                'received exit signal ['.$sig.'], forward signal to worker manager',
                ['category' => get_class($this)]
            );

            // Reap the manager ourselves (the SIGCHLD handler would terminate the queue early).
            pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD]);

            @posix_kill($managerPid, $sig);

            // This queue is pid 1 of the container: if it exits before the worker manager and
            // its workers are done, the kernel kills them and running jobs are not rescheduled.
            $deadline = microtime(true) + $this->shutdown_timeout;

            while (microtime(true) < $deadline) {
                $result = pcntl_waitpid($managerPid, $status, WNOHANG);

                if ($result === $managerPid || -1 === $result) {
                    break;
                }

                usleep(50000);
            }

            if (microtime(true) >= $deadline) {
                $this->logger->warning(
                    'worker manager did not terminate within ['.$this->shutdown_timeout.'] seconds',
                    ['category' => get_class($this)]
                );
            }
        }

        $this->exit();
    }

    protected function initWorkerManager(): void
    {
        $pid = pcntl_fork();

        if (-1 === $pid) {
            throw new SpawnForkException('failed to spawn fork manager');
        }

        if (0 === $pid) {
            try {
                $manager = $this->factory->buildManager();
                $manager->process();
            } catch (\Throwable $e) {
                $this->logger->error(
                    'worker manager crashed',
                    [
                        'category' => get_class($this),
                        'exception' => $e,
                    ]
                );

                exit(1);
            }

            exit(0);
        }

        $this->manager_pid = $pid;
    }

    protected function fetchEvents(): void
    {
        while (true) {
            $received = msg_receive(
                $this->events,
                0,
                $type,
                16384,
                $msg,
                true,
                MSG_IPC_NOWAIT | MSG_NOERROR
            );

            if (!$received) {
                return;
            }

            $this->logger->debug(
                'received systemv message type ['.$type.']',
                ['category' => get_class($this)]
            );

            switch ($type) {
                case WorkerManager::TYPE_JOB:
                    break;
                case WorkerManager::TYPE_WORKER_SPAWN:
                    if (isset($msg['_id'])) {
                        $this->emitter->emit(
                            'taskscheduler.onWorkerSpawn',
                            $msg['_id']
                        );
                    }

                    break;
                case WorkerManager::TYPE_WORKER_KILL:
                    if (isset($msg['_id'])) {
                        $this->emitter->emit(
                            'taskscheduler.onWorkerKill',
                            $msg['_id']
                        );
                    }

                    break;
                default:
                    $this->logger->warning(
                        'received unknown systemv message type ['.$type.']',
                        ['category' => get_class($this)]
                    );
            }
        }
    }

    protected function main(): void
    {
        $this->logger->info(
            'start job listener',
            ['category' => get_class($this)]
        );

        $this->catchSignal();

        $collection = $this->db->{$this->scheduler->getJobQueue()};

        $cursorWatch = $collection->watch(
            [],
            [
                'fullDocument' => 'updateLookup',
                'maxAwaitTimeMS' => 1000,
            ]
        );

        $cursorFetch = $collection->find([
            '$or' => [
                ['status' => JobInterface::STATUS_WAITING],
                ['status' => JobInterface::STATUS_POSTPONED],
            ],
        ]);

        foreach ($cursorFetch as $job) {
            $this->heartbeat();
            $this->fetchEvents();
            $this->handleJob((array) $job);
        }

        $startOrphanCheck = time();
        $startWorkerCheck = time();

        $cursorWatch->rewind();

        while ($this->loop()) {
            $this->heartbeat();

            // Nach rewind() steht der Iterator bereits auf dem ersten Event:
            // erst verarbeiten, dann next() (sonst wird das erste Event übersprungen).
            if ($cursorWatch->valid()) {
                $event = $cursorWatch->current();

                if (null !== $event && isset($event['fullDocument'])) {
                    $this->fetchEvents();
                    $this->handleJob((array) $event['fullDocument']);
                }
            }

            $cursorWatch->next();

            $now = time();

            if ($now - $startOrphanCheck >= $this->orphaned_timeout) {
                $this->rescheduleOrphanedJobs();
                $startOrphanCheck = $now;
            }

            if ($now - $startWorkerCheck >= $this->endless_worker_timeout) {
                $this->checkEndlessRunningWorkers();
                $startWorkerCheck = $now;
            }

            $this->fetchEvents();
            $this->checkQueueFill();
        }
    }

    protected function rescheduleOrphanedJobs(): self
    {
        $this->logger->debug(
            'looking for orphaned jobs',
            ['category' => get_class($this)]
        );

        $aliveUtcDatetime = new UTCDateTime(
            (time() - $this->orphaned_timeout) * 1000
        );

        $orphanedParentIds = [];

        foreach ($this->scheduler->getOrphanedProcs($aliveUtcDatetime) as $orphanedProc) {
            // A job that owns children is a parent in the job tree. Do not
            // fail it from orphan recovery: its normal worker completion path
            // checks the final child states and fails the parent if necessary.
            // This keeps the parent's failure from interrupting its siblings.
            $data = $orphanedProc->getData();
            $isChildJob = is_array($data)
                && isset($data['parent'])
                && null !== $data['parent'];
            $hasChildProcs = false;

            foreach ($this->scheduler->getChildProcs($orphanedProc->getId()) as $childProc) {
                $hasChildProcs = true;

                break;
            }

            if (!$isChildJob && $hasChildProcs) {
                $orphanedParentIds[(string) $orphanedProc->getId()] = $orphanedProc->getId();
                $this->logger->debug(
                    'orphaned parent job [{job}] deferred until child jobs are handled',
                    [
                        'category' => get_class($this),
                        'job' => (string) $orphanedProc->getId(),
                    ]
                );

                continue;
            }

            // Only the orphaned leaf job is failed here. Do not emit the
            // orphan-reschedule event: that event creates a replacement job
            // (often POSTPONED), while the parent should observe this FAILED
            // child during its normal checkChildJobs() completion path.
            $result = $this->failJobAndNotifyJobClass($orphanedProc);

            if (1 === $result->getModifiedCount()) {
                $this->logger->warning(
                    'orphaned leaf job [{job}] marked as failed',
                    [
                        'category' => get_class($this),
                        'job' => (string) $orphanedProc->getId(),
                    ]
                );
            }
        }

        // Reconcile orphaned parents after processing orphaned children. If all
        // children are terminal and at least one was canceled, the parent must
        // not remain PROCESSING forever: propagate CANCELED to the parent.
        $collection = $this->db->{$this->scheduler->getJobQueue()};
        foreach ($orphanedParentIds as $parentId) {
            $children = $this->scheduler->getChildProcs($parentId);
            $hasCanceledChild = false;
            $hasFailedChild = false;
            $hasPendingChild = false;

            foreach ($children as $childProc) {
                $childStatus = $childProc->getStatus();

                if (JobInterface::STATUS_CANCELED === $childStatus) {
                    $hasCanceledChild = true;
                }

                if (JobInterface::STATUS_FAILED === $childStatus) {
                    $hasFailedChild = true;
                }

                if (in_array($childStatus, JobInterface::PENDING_JOBS, true)) {
                    $hasPendingChild = true;

                    break;
                }
            }

            // Fail the parent only after all children are terminal. Use the
            // regular helper to preserve the parent notification handling.
            if (!$hasPendingChild && $hasFailedChild) {
                $parentProc = $this->scheduler->getJob($parentId);
                $result = $this->failJobAndNotifyJobClass($parentProc);

                if (1 === $result->getModifiedCount()) {
                    $this->logger->warning(
                        'orphaned parent job [{job}] marked as failed because a child failed',
                        [
                            'category' => get_class($this),
                            'job' => (string) $parentId,
                        ]
                    );
                }

                continue;
            }

            if (!$hasPendingChild && $hasCanceledChild) {
                $result = $collection->updateOne(
                    [
                        '_id' => $parentId,
                        'status' => JobInterface::STATUS_PROCESSING,
                    ],
                    ['$set' => [
                        'status' => JobInterface::STATUS_CANCELED,
                        'ended' => new UTCDateTime(),
                    ]]
                );

                if (1 === $result->getModifiedCount()) {
                    $this->logger->warning(
                        'orphaned parent job [{job}] marked as canceled because a child was canceled',
                        [
                            'category' => get_class($this),
                            'job' => (string) $parentId,
                        ]
                    );
                }
            }
        }

        return $this;
    }

    protected function failJobAndNotifyJobClass(Process $job): UpdateResult
    {
        $jobId = $job->getId();
        $collection = $this->db->{$this->scheduler->getJobQueue()};

        /*
         * Orphan recovery fails jobs directly instead of going through the
         * Worker retry path. Preserve the normal retry policy here as well:
         * create the replacement before publishing FAILED, so the parent /
         * worker manager cannot observe the terminal state before the retry
         * has been inserted. A negative retry value means unlimited retries.
         */
        $options = $job->getOptions();
        $retry = isset($options[Scheduler::OPTION_RETRY])
            ? (int) $options[Scheduler::OPTION_RETRY]
            : 0;

        if (0 !== $retry) {
            // A worker can die after claiming the retry but before inserting
            // it. In that case the boolean claim would permanently suppress
            // retries. Treat claims older than five minutes as abandoned and
            // allow one worker to take them over. Keep fresh claims exclusive
            // so concurrent orphan scans cannot create duplicate retries.
            $claimStaleBefore = new UTCDateTime((time() - 300) * 1000);
            $claim = $collection->updateOne(
                [
                    '_id' => $jobId,
                    'status' => ['$in' => [
                        JobInterface::STATUS_PROCESSING,
                        JobInterface::STATUS_WAITING,
                    ]],
                    '$or' => [
                        ['reschedule_claimed' => ['$ne' => true]],
                        ['reschedule_claimed_at' => ['$lt' => $claimStaleBefore]],
                        ['reschedule_claimed_at' => ['$exists' => false]],
                    ],
                ],
                ['$set' => [
                    'reschedule_claimed' => true,
                    'reschedule_claimed_at' => new UTCDateTime(),
                ]]
            );

            if (1 === $claim->getModifiedCount()) {
                if ($retry > 0) {
                    $options[Scheduler::OPTION_RETRY] = $retry - 1;
                }
                $retryInterval = isset($options[Scheduler::OPTION_RETRY_INTERVAL])
                    ? max(0, (int) $options[Scheduler::OPTION_RETRY_INTERVAL])
                    : 0;
                $options[Scheduler::OPTION_AT] = time() + $retryInterval;

                try {
                    $this->scheduler->addJob(
                        $job->getClass(),
                        $job->getData(),
                        $options
                    );
                } catch (\Throwable $e) {
                    $collection->updateOne(
                        ['_id' => $jobId, 'reschedule_claimed' => true],
                        ['$unset' => [
                            'reschedule_claimed' => '',
                            'reschedule_claimed_at' => '',
                        ]]
                    );
                    $this->logger->error(
                        'failed to schedule retry for orphaned job [{job}]',
                        [
                            'category' => get_class($this),
                            'job' => (string) $jobId,
                            'exception' => $e,
                        ]
                    );
                }
            }
        }

        $result = $collection->updateOne(
            [
                '_id' => $jobId,
                'status' => [
                    '$in' => [
                        JobInterface::STATUS_PROCESSING,
                        JobInterface::STATUS_WAITING,
                    ],
                ],
            ],
            [
                '$set' => [
                    'status' => JobInterface::STATUS_FAILED,
                    'ended' => new UTCDateTime(),
                ],
            ]
        );

        if (1 !== $result->getMatchedCount() || null === $this->container) {
            return $result;
        }

        try {
            $instance = $this->container->get($job->getClass());
        } catch (\Throwable $e) {
            $this->logger->error(
                'could not resolve job class for notification',
                [
                    'category' => get_class($this),
                    'class' => $job->getClass(),
                    'exception' => $e,
                ]
            );

            return $result;
        }

        if (!method_exists($instance, 'notification')) {
            $this->logger->info(
                'method notification() does not exist on instance',
                ['category' => get_class($this)]
            );

            return $result;
        }

        $currentJob = $this->scheduler->getJob($jobId)->toArray();

        if (isset($currentJob['notification_sent'])) {
            return $result;
        }

        try {
            $instance->notification(
                JobInterface::STATUS_FAILED,
                $currentJob
            );

            $this->db->{$this->scheduler->getJobQueue()}->updateOne(
                ['_id' => $jobId],
                ['$set' => ['notification_sent' => true]]
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'job failure notification failed',
                [
                    'category' => get_class($this),
                    'job' => (string) $jobId,
                    'exception' => $e,
                ]
            );
        }

        return $result;
    }

    protected function checkEndlessRunningWorkers(): self
    {
        $this->logger->debug(
            'looking for endless running workers',
            ['category' => get_class($this)]
        );

        $collection = $this->db->{$this->scheduler->getJobQueue()};

        $waitingJobs = $collection->find([
            'status' => JobInterface::STATUS_WAITING,
        ])->toArray();

        $processingJobs = $collection->find([
            'status' => JobInterface::STATUS_PROCESSING,
        ])->toArray();

        $numberWaiting = count($waitingJobs);
        $numberProcessing = count($processingJobs);

        $this->logger->debug(
            'found [{jobs_waiting}] waiting jobs and [{jobs_processing}] processing jobs',
            [
                'category' => get_class($this),
                'jobs_waiting' => $numberWaiting,
                'jobs_processing' => $numberProcessing,
            ]
        );

        if ($numberWaiting > $this->waiting_jobs_for_endless_worker && 0 === $numberProcessing) {
            $this->endWaitingJobsAndEndWorkerManager();

            return $this;
        }

        if (0 === $numberWaiting || $numberProcessing > 0) {
            $this->waiting_jobs_without_processing = false;
            $this->waiting_jobs = [];

            return $this;
        }

        $timedOutJobIds = [];

        foreach ($waitingJobs as $job) {
            if (
                !isset($job['started'])
                || null === $job['started']
            ) {
                continue;
            }

            if (!method_exists($job['started'], 'toDateTime')) {
                continue;
            }

            $started = $job['started']->toDateTime()->getTimestamp();

            if (time() - $started <= $this->waiting_time_for_endless_worker) {
                continue;
            }

            $timedOutJobIds[] = (string) $job['_id'];
        }

        if (0 === count($timedOutJobIds)) {
            return $this;
        }

        if ($this->waiting_jobs_without_processing) {
            foreach ($timedOutJobIds as $jobId) {
                if (in_array($jobId, $this->waiting_jobs, true)) {
                    $this->logger->warning(
                        'found same waiting job with id ['.$jobId.'] after ['.
                        $this->waiting_time_for_endless_worker.
                        's] without processing jobs. exit WorkerManager.',
                        ['category' => get_class($this)]
                    );

                    $this->endWaitingJobsAndEndWorkerManager();

                    return $this;
                }
            }
        }

        $this->waiting_jobs = $timedOutJobIds;
        $this->waiting_jobs_without_processing = true;

        $this->logger->warning(
            'found waiting jobs without processing jobs. check again after ['.
            $this->endless_worker_timeout.']s',
            ['category' => get_class($this)]
        );

        return $this;
    }

    protected function handleJob(array $job): self
    {
        if (!isset($job['_id'], $job['status'])) {
            return $this;
        }

        $this->logger->debug(
            'received job ['.$job['_id'].'], write in systemv message queue',
            ['category' => get_class($this)]
        );

        // Never send blocking: if the systemv queue is full (worker manager busy or stuck)
        // a blocking msg_send would freeze the whole queue process without any log entry.
        $errno = 0;
        $deadline = microtime(true) + $this->job_send_timeout;

        do {
            // The application error handler turns every php warning (also with @) into an
            // ErrorException: a full queue (EAGAIN) must not terminate the queue process.
            try {
                if (msg_send(
                    $this->queue,
                    WorkerManager::TYPE_JOB,
                    $job,
                    true,
                    false,
                    $errno
                )) {
                    return $this;
                }
            } catch (\Throwable $e) {
                if (0 === $errno && false !== stripos($e->getMessage(), 'temporarily unavailable')) {
                    $errno = defined('MSG_EAGAIN') ? MSG_EAGAIN : 11;
                }
            }

            if ((defined('MSG_EAGAIN') ? MSG_EAGAIN : 11) !== $errno) {
                break;
            }

            usleep(50000);
        } while (microtime(true) < $deadline);

        $this->logger->error(
            'failed to send job to worker manager',
            [
                'category' => get_class($this),
                'job' => (string) $job['_id'],
                'errno' => $errno,
            ]
        );

        return $this;
    }

    protected function catchSignal(): self
    {
        pcntl_async_signals(true);

        pcntl_signal(SIGTERM, [$this, 'cleanup']);
        pcntl_signal(SIGINT, [$this, 'cleanup']);
        pcntl_signal(SIGCHLD, [$this, 'exitWorkerManager']);

        return $this;
    }

    protected function endWaitingJobsAndEndWorkerManager(): void
    {
        $result = $this->db->{$this->scheduler->getJobQueue()}->updateMany(
            [
                'status' => JobInterface::STATUS_WAITING,
            ],
            [
                '$set' => [
                    'status' => JobInterface::STATUS_FAILED,
                    'worker' => null,
                    'ended' => new UTCDateTime(),
                ],
            ]
        );

        $this->logger->warning(
            'failed [{jobs}] waiting jobs because no worker was processing jobs',
            [
                'category' => get_class($this),
                'jobs' => $result->getModifiedCount(),
            ]
        );

        if (null !== $this->manager_pid) {
            $this->exitWorkerManager(
                SIGTERM,
                ['pid' => $this->manager_pid]
            );
        }
    }

    /**
     * Touch the heartbeat file (used by the Kubernetes liveness probe).
     *
     * A queue process which is blocked (e.g. in msg_send) stops updating the file.
     */
    protected function heartbeat(): void
    {
        $now = time();

        if ($now === $this->last_heartbeat) {
            return;
        }

        $this->last_heartbeat = $now;
        try {
            touch(sys_get_temp_dir().'/queue-alive');
        } catch (\Throwable $e) {
            // Heartbeat is diagnostics only and must never terminate the process
            // (a framework error handler may turn the touch() warning into an exception).
            // A stale heartbeat file makes the liveness probe fail instead.
        }
    }

    /**
     * Log a warning if the systemv message queue fills up (deadlock early warning).
     */
    protected function checkQueueFill(): void
    {
        $now = time();

        if ($now - $this->last_queue_check < 60) {
            return;
        }

        $this->last_queue_check = $now;

        try {
            $stat = msg_stat_queue($this->queue);

            if (!is_array($stat)) {
                return;
            }

            $qnum = (int) ($stat['msg_qnum'] ?? 0);
            $qbytes = (int) ($stat['msg_qbytes'] ?? 0);

            if ($qnum > 10) {
                $this->logger->warning('systemv message queue is filling up', [
                    'category' => get_class($this),
                    'messages' => $qnum,
                    'max_bytes' => $qbytes,
                ]);
            }
        } catch (\Throwable $e) {
            // diagnostics only, never terminate the queue because of it
        }
    }
}
