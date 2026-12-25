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

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Database;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use TaskScheduler\Exception\InvalidArgumentException;
use TaskScheduler\Exception\SpawnForkException;

class WorkerManager
{
    use InjectTrait;

    public const OPTION_PM = 'pm';
    public const OPTION_MAX_CHILDREN = 'max_children';
    public const OPTION_MIN_CHILDREN = 'min_children';

    public const PM_DYNAMIC = 'dynamic';
    public const PM_STATIC = 'static';
    public const PM_ONDEMAND = 'ondemand';

    public const TYPE_JOB = 1;
    public const TYPE_WORKER_SPAWN = 2;
    public const TYPE_WORKER_KILL = 3;
    public const TYPE_WORKER_ORPHANED_JOB = 4;

    protected $pm = self::PM_DYNAMIC;

    protected $scheduler;

    protected $db;

    protected $logger;

    protected $container;

    protected $max_children = 2;

    protected $min_children = 1;

    protected $forks = [];

    protected $job_map = [];

    protected $queue;

    /**
     * System V message queue for events to the queue process (worker spawn/kill).
     */
    protected $events;

    /**
     * Timestamp of the last worker reconciliation.
     *
     * @var int
     */
    protected $last_reconcile = 0;

    /**
     * Seconds to wait for the workers to terminate on shutdown (SIGTERM/SIGINT).
     *
     * Workers reschedule their current job on SIGTERM, this takes a few seconds. Must be
     * smaller than the queue's wait time and terminationGracePeriodSeconds of the pod.
     *
     * @var int
     */
    protected $shutdown_timeout = 25;

    /**
     * True as soon as the shutdown started, no new workers are spawned anymore.
     *
     * @var bool
     */
    protected $shutting_down = false;

    /**
     * Timestamp of the last heartbeat file update.
     *
     * @var int
     */
    protected $last_heartbeat = 0;

    protected $onhold = [];

    /**
     * ID of the worker which is reserved for child jobs (null if there is none).
     *
     * @var null|string
     */
    protected $child_worker;

    protected $factory;

    protected $sent_notifications = [];

    public function __construct(
        Database $db,
        WorkerFactoryInterface $factory,
        LoggerInterface $logger,
        Scheduler $scheduler,
        array $config = [],
        ?ContainerInterface $container = null
    ) {
        $this->db = $db;
        $this->logger = $logger;
        $this->setOptions($config);
        $this->factory = $factory;
        $this->scheduler = $scheduler;
        $this->container = $container;
    }

    public function setOptions(array $config = []): self
    {
        foreach ($config as $option => $value) {
            switch ($option) {
                case self::OPTION_MAX_CHILDREN:
                case self::OPTION_MIN_CHILDREN:
                    if (!is_int($value) || $value < 0) {
                        throw new InvalidArgumentException($option.' needs to be a non-negative integer');
                    }

                    $this->{$option} = $value;

                    break;
                case self::OPTION_PM:
                    if (!in_array($value, [
                        self::PM_STATIC,
                        self::PM_DYNAMIC,
                        self::PM_ONDEMAND,
                    ], true)) {
                        throw new InvalidArgumentException($value.' is not a valid process handling type (static, dynamic, ondemand)');
                    }

                    $this->{$option} = $value;

                    break;
                default:
                    throw new InvalidArgumentException('invalid option '.$option.' given');
            }
        }

        if ($this->min_children > $this->max_children) {
            throw new InvalidArgumentException('option min_children must not be greater than option max_children');
        }

        return $this;
    }

    public function process(): void
    {
        $key = ftok(__DIR__.DIRECTORY_SEPARATOR.'Queue.php', 't');

        if (-1 === $key) {
            throw new SpawnForkException('failed to create System V message queue key');
        }

        $this->queue = msg_get_queue($key);

        if (false === $this->queue) {
            throw new SpawnForkException('failed to create System V message queue');
        }

        $eventsKey = ftok(__DIR__.DIRECTORY_SEPARATOR.'Queue.php', 'e');

        if (-1 === $eventsKey) {
            throw new SpawnForkException('failed to create System V event queue key');
        }

        $this->events = msg_get_queue($eventsKey);

        if (false === $this->events) {
            throw new SpawnForkException('failed to create System V event queue');
        }

        $this->catchSignal();
        $this->spawnInitialWorkers();
        $this->main();
    }

    public function exitWorker(int $sig, array $pid): self
    {
        $this->logger->debug(
            'received SIGCHLD ['.$sig.'], reap exited workers',
            ['category' => get_class($this)]
        );

        $this->reapWorkers($sig);
        $this->spawnMinimumWorkers();

        return $this;
    }

    /**
     * Reap all exited workers and drop forks of processes which do not exist anymore.
     *
     * Signals of the same type are coalesced by the kernel, a single SIGCHLD may stand
     * for several exited workers. Reaping only the pid of one signal leaves the others
     * in $this->forks forever and the manager would believe max_children is reached.
     */
    protected function reapWorkers(int $sig): void
    {
        while (($childPid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            $this->logger->debug(
                'worker ['.$childPid.'] exited',
                ['category' => get_class($this)]
            );

            $this->removeFork($childPid, $sig);
        }

        foreach ($this->forks as $process) {
            if (!$this->processExists((int) $process)) {
                $this->logger->warning(
                    'worker with pid ['.$process.'] does not exist anymore, remove it',
                    ['category' => get_class($this)]
                );

                $this->removeFork((int) $process, $sig);
            }
        }
    }

    /**
     * End a forked child process without the regular PHP shutdown.
     *
     * A process which was forked from a process with an initialized V8 platform (v8js) hangs
     * forever while PHP and its extensions shut down, the platform's worker threads do not exist
     * in the child. SIGKILL skips the shutdown, there is nothing to clean up in a child: the
     * kernel closes all file descriptors and the parent is notified by SIGCHLD.
     */
    protected function terminateProcess(int $code): void
    {
        try {
            foreach (['STDOUT', 'STDERR'] as $name) {
                if (defined($name) && is_resource(constant($name))) {
                    fflush(constant($name));
                }
            }
        } catch (\Throwable $e) {
            // best effort
        }

        posix_kill(getmypid(), SIGKILL);

        // not reached, unless the signal could not be sent
        exit($code);
    }

    protected function processExists(int $pid): bool
    {
        try {
            return posix_kill($pid, 0);
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function removeFork(int $childPid, int $sig): void
    {
        foreach ($this->forks as $id => $process) {
            if ((int) $process !== $childPid) {
                continue;
            }

            unset($this->forks[$id], $this->job_map[$id]);

            $this->sendMessage(self::TYPE_WORKER_KILL, [
                '_id' => new ObjectId((string) $id),
                'pid' => $childPid,
                'sig' => $sig,
            ]);

            return;
        }
    }

    /**
     * Periodic safety net in case a SIGCHLD got lost.
     */
    protected function reconcileForks(): void
    {
        $now = time();

        if ($now - $this->last_reconcile < 5) {
            return;
        }

        $this->last_reconcile = $now;

        $blocked = $this->blockSigchld();

        try {
            $this->reapWorkers(SIGCHLD);
            $this->spawnMinimumWorkers();
        } finally {
            $this->unblockSigchld($blocked);
        }

        $this->spawnWorkerForWaitingJobs();
    }

    /**
     * Spawn a worker if jobs are waiting (or postponed and overdue) and max_children is not reached.
     *
     * New workers are otherwise only spawned by job events. If a worker gets killed while jobs
     * are already waiting there is no further event, and min_children may be satisfied by a
     * worker which is blocked by a parent job waiting for exactly those jobs.
     */
    protected function spawnWorkerForWaitingJobs(): void
    {
        if (
            self::PM_DYNAMIC !== $this->pm
            || $this->shutting_down
            || $this->count() >= $this->max_children
        ) {
            return;
        }

        try {
            $job = $this->db->{$this->scheduler->getJobQueue()}->findOne(
                [
                    'options.force_spawn' => ['$ne' => true],
                    '$or' => [
                        [
                            'status' => JobInterface::STATUS_WAITING,
                            'worker' => null,
                            'created' => ['$lt' => new UTCDateTime((time() - 10) * 1000)],
                        ],
                        // Overdue postponed jobs are woken up by workers. The remaining worker may be
                        // reserved for child jobs and never wakes up a postponed root job.
                        [
                            'status' => JobInterface::STATUS_POSTPONED,
                            'options.at' => ['$lte' => time() - 10],
                        ],
                    ],
                ],
                ['projection' => ['_id' => 1]]
            );
        } catch (\Throwable $e) {
            $this->logger->error('failed to look for waiting jobs', [
                'category' => get_class($this),
                'exception' => $e,
            ]);

            return;
        }

        if (null === $job) {
            return;
        }

        $this->logger->info(
            'jobs are waiting and max_children is not reached, spawn new worker',
            ['category' => get_class($this)]
        );

        $this->spawnWorker();
    }

    /**
     * Remove all worker assignments of a job.
     */
    protected function forgetJob(string $job): void
    {
        foreach (array_keys($this->job_map, $job, true) as $worker) {
            unset($this->job_map[$worker]);
        }
    }

    /**
     * Whether the next worker must be reserved for child jobs.
     *
     * A parent job occupies its worker until all its children are done. The last free slot
     * never accepts root jobs, otherwise parents may occupy all slots and wait forever.
     */
    protected function needsChildWorker(): bool
    {
        if (self::PM_ONDEMAND === $this->pm) {
            return false;
        }

        $slots = self::PM_STATIC === $this->pm ? $this->min_children : $this->max_children;

        return $slots > 1
            && (null === $this->child_worker || !isset($this->forks[$this->child_worker]))
            && $this->count() >= $slots - 1;
    }

    /**
     * Block SIGCHLD, returns true if it was not blocked before.
     */
    protected function blockSigchld(): bool
    {
        pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD], $old);

        return !is_array($old) || !in_array(SIGCHLD, $old, true);
    }

    protected function unblockSigchld(bool $blockedByUs): void
    {
        if ($blockedByUs) {
            pcntl_sigprocmask(SIG_UNBLOCK, [SIGCHLD]);
        }
    }

    public function count(): int
    {
        return count($this->forks);
    }

    public function cleanup(int $sig): void
    {
        $this->logger->debug(
            'received signal ['.$sig.']',
            ['category' => get_class($this)]
        );

        foreach ($this->getForks() as $id => $pid) {
            $this->logger->debug(
                'forward signal ['.$sig.'] to worker ['.$id.'] running with pid ['.$pid.']',
                ['category' => get_class($this)]
            );

            if ((int) $pid > 0) {
                @posix_kill((int) $pid, $sig);
            }
        }

        $this->waitForWorkers();

        $this->exit();
    }

    /**
     * Wait until all workers are gone, otherwise they are killed together with the pid 1 of the
     * container before they were able to reschedule their current job.
     */
    protected function waitForWorkers(): void
    {
        $this->shutting_down = true;
        $deadline = microtime(true) + $this->shutdown_timeout;
        $remaining = count($this->forks);

        if ($remaining > 0) {
            $this->logger->info(
                'waiting for ['.$remaining.'] workers to terminate',
                ['category' => get_class($this)]
            );
        }

        while (microtime(true) < $deadline) {
            $childPid = pcntl_waitpid(-1, $status, WNOHANG);

            if (-1 === $childPid) {
                // no children left
                return;
            }

            if ($childPid > 0) {
                foreach ($this->forks as $id => $process) {
                    if ((int) $process === $childPid) {
                        unset($this->forks[$id], $this->job_map[$id]);
                    }
                }

                continue;
            }

            usleep(50000);
        }

        $this->logger->warning(
            'workers did not terminate within ['.$this->shutdown_timeout.'] seconds, kill remaining workers',
            ['category' => get_class($this)]
        );

        foreach ($this->forks as $process) {
            @posix_kill((int) $process, SIGKILL);
        }
    }

    protected function spawnInitialWorkers(): void
    {
        $this->logger->debug(
            'spawn initial ['.$this->min_children.'] workers',
            ['category' => get_class($this)]
        );

        if (
            self::PM_DYNAMIC === $this->pm
            || self::PM_STATIC === $this->pm
        ) {
            for ($i = $this->count(); $i < $this->min_children; ++$i) {
                $this->spawnWorker();
            }
        }
    }

    protected function spawnMinimumWorkers(): void
    {
        if (self::PM_ONDEMAND === $this->pm || $this->shutting_down) {
            return;
        }

        $this->logger->debug(
            'verify that the minimum number ['.$this->min_children.'] of workers are running',
            ['category' => get_class($this)]
        );

        for ($i = $this->count(); $i < $this->min_children; ++$i) {
            $this->spawnWorker();
        }
    }

    protected function spawnWorker(?ObjectId $job = null)
    {
        $this->logger->debug(
            'spawn new worker',
            ['category' => get_class($this)]
        );

        $id = new ObjectId();

        // Block SIGCHLD until the fork is registered in $this->forks: a worker which exits
        // immediately would otherwise be reaped before it is known and leave a stale entry.
        $blocked = $this->blockSigchld();
        $childJobsOnly = null === $job && $this->needsChildWorker();
        $pid = pcntl_fork();

        if (-1 === $pid) {
            $this->unblockSigchld($blocked);

            throw new SpawnForkException('failed to spawn new worker');
        }

        if (0 === $pid) {
            // The worker does not manage children, drop the manager's SIGCHLD handling.
            pcntl_sigprocmask(SIG_UNBLOCK, [SIGCHLD]);
            pcntl_signal(SIGCHLD, SIG_DFL);

            try {
                $worker = $this->factory->buildWorker($id);

                if (null === $job) {
                    $worker->setChildJobsOnly($childJobsOnly);
                    $worker->setExitAfterFailure(true);
                    $worker->processAll();
                } else {
                    $worker->processOne($job);
                }
            } catch (\Throwable $e) {
                $this->logger->error('worker process failed', [
                    'category' => get_class($this),
                    'worker' => (string) $id,
                    'exception' => $e,
                ]);

                $this->terminateProcess(1);
            }

            $this->terminateProcess(0);
        }

        $this->forks[(string) $id] = $pid;

        if ($childJobsOnly) {
            $this->child_worker = (string) $id;
        }

        $this->unblockSigchld($blocked);

        // Informational event only, a lost event must not affect the worker.
        $this->sendMessage(self::TYPE_WORKER_SPAWN, [
            '_id' => $id,
            'pid' => $pid,
        ]);

        $this->logger->debug(
            'spawned worker ['.$id.'] with pid ['.$pid.']',
            ['category' => get_class($this)]
        );

        return $pid;
    }

    protected function getForks(): array
    {
        return $this->forks;
    }

    protected function main(): void
    {
        while ($this->loop()) {
            $this->heartbeat();
            $this->reconcileForks();

            if (count($this->onhold) > 0) {
                usleep(200);
                $this->processLocalQueue();
            }

            $received = msg_receive(
                $this->queue,
                0,
                $type,
                16384,
                $msg,
                true,
                MSG_IPC_NOWAIT | MSG_NOERROR
            );

            if ($received) {
                $this->logger->debug(
                    'received systemv message type ['.$type.']',
                    ['category' => get_class($this)]
                );

                switch ($type) {
                    case self::TYPE_JOB:
                        $this->handleJob($msg);

                        break;
                    case self::TYPE_WORKER_SPAWN:
                    case self::TYPE_WORKER_KILL:
                        break;
                    case self::TYPE_WORKER_ORPHANED_JOB:
                        $this->handleOrphanedJob($msg);

                        break;
                    default:
                        $this->logger->warning(
                            'received unknown systemv message type ['.$type.']',
                            ['category' => get_class($this)]
                        );
                }
            } else {
                // Keine Nachricht vorhanden: nicht im Busy-Loop drehen (CPU-Throttling im Container).
                usleep(20000);
            }
        }
    }

    protected function handleJob(array $event): self
    {
        if (!isset($event['status'], $event['_id'])) {
            $this->logger->warning('received invalid job event', [
                'category' => get_class($this),
                'event' => $event,
            ]);

            return $this;
        }

        $this->logger->debug(
            'handle event ['.$event['status'].'] for job ['.$event['_id'].']',
            ['category' => get_class($this)]
        );

        switch ((int) $event['status']) {
            case JobInterface::STATUS_WAITING:
            case JobInterface::STATUS_POSTPONED:
                // Not processed by any worker (anymore). A stale entry of the worker which postponed
                // the job would get this worker killed if the job fails later on another worker.
                $this->forgetJob((string) $event['_id']);

                return $this->handleNewJob($event);
            case JobInterface::STATUS_PROCESSING:
                if (isset($event['worker'])) {
                    $this->forgetJob((string) $event['_id']);
                    $this->job_map[(string) $event['worker']] = (string) $event['_id'];
                }

                return $this;
            case JobInterface::STATUS_DONE:
                $worker = array_search(
                    (string) $event['_id'],
                    $this->job_map,
                    true
                );

                if (false !== $worker) {
                    unset($this->job_map[$worker]);
                }

                return $this;
            case JobInterface::STATUS_CANCELED:
            case JobInterface::STATUS_FAILED:
            case JobInterface::STATUS_TIMEOUT:
                if (isset($event['worker'])) {
                    // The job knows its worker. Ignore it if the worker already processes another job.
                    $worker = (string) $event['worker'];

                    if (($this->job_map[$worker] ?? null) !== (string) $event['_id']) {
                        $worker = false;
                    }
                } else {
                    $worker = array_search(
                        (string) $event['_id'],
                        $this->job_map,
                        true
                    );
                }

                if (false === $worker) {
                    return $this;
                }

                $this->logger->debug(
                    'received failure event for job ['.$event['_id'].'] running on worker ['.$worker.']',
                    ['category' => get_class($this)]
                );

                if (isset($this->forks[$worker])) {
                    $this->logger->debug(
                        'found running worker ['.$worker.'] on this queue node, terminate it now',
                        ['category' => get_class($this)]
                    );

                    unset($this->job_map[$worker]);

                    @posix_kill($this->forks[$worker], SIGKILL);
                }

                if (JobInterface::STATUS_CANCELED === (int) $event['status']) {
                    $this->sendCancellationNotification($event);
                }

                return $this;
            default:
                $this->logger->warning(
                    'received event ['.$event['_id'].'] with unknown status ['.$event['status'].']',
                    ['category' => get_class($this)]
                );

                return $this;
        }
    }

    protected function sendCancellationNotification(array $event): void
    {
        if (null === $this->container) {
            return;
        }

        $jobId = (string) $event['_id'];

        if (in_array($jobId, $this->sent_notifications, true)) {
            return;
        }

        if (!isset($event['class'])) {
            return;
        }

        $this->sent_notifications[] = $jobId;

        // Resolving the job class from the container initializes its dependencies (for example the
        // V8 platform including its worker threads). That must never happen in this process: all
        // workers are forked from it and a fork of a process with an initialized V8 platform hangs
        // forever (the worker threads do not exist in the child), the worker never processes a job
        // and occupies its slot. Therefore the notification is sent from a short-lived child.
        $blocked = $this->blockSigchld();
        $pid = pcntl_fork();

        if (-1 === $pid) {
            $this->unblockSigchld($blocked);
            $this->sent_notifications = array_diff($this->sent_notifications, [$jobId]);

            $this->logger->error('failed to fork process to send cancellation notification', [
                'category' => get_class($this),
                'job' => $jobId,
            ]);

            return;
        }

        if (0 === $pid) {
            // this process is no worker manager, drop its signal handling
            pcntl_sigprocmask(SIG_UNBLOCK, [SIGCHLD]);
            pcntl_signal(SIGCHLD, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_signal(SIGINT, SIG_DFL);

            try {
                $this->notifyCancellation($event);
            } catch (\Throwable $e) {
                $this->logger->error('job cancellation notification failed', [
                    'category' => get_class($this),
                    'job' => $jobId,
                    'exception' => $e,
                ]);
            }

            $this->terminateProcess(0);
        }

        $this->unblockSigchld($blocked);
    }

    /**
     * Send the cancellation notification, only call this in a separate process
     * (see sendCancellationNotification()).
     */
    protected function notifyCancellation(array $event): void
    {
        if (null === $this->container) {
            return;
        }

        $jobId = (string) $event['_id'];

        try {
            $instance = $this->container->get($event['class']);
        } catch (\Throwable $e) {
            $this->logger->error('could not resolve notification class', [
                'category' => get_class($this),
                'class' => $event['class'],
                'exception' => $e,
            ]);

            return;
        }

        if (!method_exists($instance, 'notification')) {
            $this->logger->info(
                'method notification() does not exist on instance',
                ['category' => get_class($this)]
            );

            return;
        }

        $job = $this->scheduler->getJob($event['_id'])->toArray();

        if (isset($job['notification_sent'])) {
            return;
        }

        try {
            $instance->notification(JobInterface::STATUS_CANCELED, $job);

            $this->db->{$this->scheduler->getJobQueue()}->updateOne(
                ['_id' => $event['_id']],
                ['$set' => ['notification_sent' => true]]
            );
        } catch (\Throwable $e) {
            $this->logger->error('job cancellation notification failed', [
                'category' => get_class($this),
                'job' => $jobId,
                'exception' => $e,
            ]);
        }
    }

    protected function processLocalQueue(): self
    {
        foreach ($this->onhold as $id => $job) {
            $at = isset($job['options']['at'])
                ? (int) $job['options']['at']
                : 0;

            $forceSpawn = !empty($job['options']['force_spawn']);

            if ($at > time()) {
                continue;
            }

            if (!$forceSpawn && $this->count() >= $this->max_children) {
                continue;
            }

            unset($this->onhold[$id]);

            $this->logger->debug(
                'release job ['.$id.'] from local queue',
                ['category' => get_class($this)]
            );

            $this->spawnWorker($job['_id']);
        }

        return $this;
    }

    protected function handleNewJob(array $job): self
    {
        $options = isset($job['options']) && is_array($job['options'])
            ? $job['options']
            : [];

        $forceSpawn = !empty($options[Scheduler::OPTION_FORCE_SPAWN]);
        $at = isset($options[Scheduler::OPTION_AT])
            ? (int) $options[Scheduler::OPTION_AT]
            : 0;

        if ($forceSpawn) {
            if ($at > time()) {
                $this->onhold[(string) $job['_id']] = $job;

                return $this;
            }

            $this->spawnWorker($job['_id']);

            return $this;
        }

        if (self::PM_ONDEMAND === $this->pm) {
            if ($at > time() || $this->count() >= $this->max_children) {
                $this->onhold[(string) $job['_id']] = $job;

                return $this;
            }

            $this->spawnWorker($job['_id']);

            return $this;
        }

        if (
            $this->count() < $this->max_children
            && self::PM_DYNAMIC === $this->pm
        ) {
            $this->spawnWorker();
        }

        return $this;
    }

    protected function catchSignal(): self
    {
        pcntl_async_signals(true);

        pcntl_signal(SIGTERM, [$this, 'cleanup']);
        pcntl_signal(SIGINT, [$this, 'cleanup']);
        pcntl_signal(SIGCHLD, [$this, 'exitWorker']);

        return $this;
    }

    protected function handleOrphanedJob(array $job): void
    {
        if (!isset($job['_id'], $job['class'])) {
            return;
        }

        $workerId = isset($job['worker']) ? (string) $job['worker'] : 'unknown';
        $this->logger->warning(
            'reschedule orphaned job ['.$job['_id'].'] from worker ['.$workerId.']',
            ['category' => get_class($this)]
        );

        $collection = $this->db->{$this->scheduler->getJobQueue()};

        // Share the atomic claim with Worker::processJob(). An orphan event
        // and the still-unwinding worker can observe the same failure; only one
        // of them may create the replacement job.
        $claim = $collection->updateOne(
            [
                '_id' => $job['_id'],
                'reschedule_claimed' => ['$ne' => true],
                'orphan_reschedule_claimed' => ['$ne' => true],
            ],
            ['$set' => [
                'reschedule_claimed' => true,
                'orphan_reschedule_claimed' => true,
            ]]
        );

        if (1 !== $claim->getModifiedCount()) {
            $this->logger->debug(
                'orphaned job ['.$job['_id'].'] is already being or has been rescheduled',
                ['category' => get_class($this)]
            );

            return;
        }

        try {
            // BSON documents may arrive as objects; Scheduler::addJob requires arrays.
            $data = $job['data'] ?? [];
            if ($data instanceof \Traversable) {
                $data = iterator_to_array($data);
            } elseif (is_object($data)) {
                $data = get_object_vars($data);
            }
            if (!is_array($data)) {
                $data = [];
            }
            $data['orphaned_parent_id'] = $job['_id'];

            $options = $job['options'] ?? [];
            if ($options instanceof \Traversable) {
                $options = iterator_to_array($options);
            } elseif (is_object($options)) {
                $options = get_object_vars($options);
            }
            if (!is_array($options)) {
                $options = [];
            }
            $options = $this->scheduler->setJobOptionsType($options);

            // An orphaned job is treated as a failed attempt: consume one retry
            // and schedule it using retry_interval. -1 means unlimited retries.
            $retry = isset($options[Scheduler::OPTION_RETRY])
                ? (int) $options[Scheduler::OPTION_RETRY]
                : 0;

            if (0 !== $retry) {
                if ($retry > 0) {
                    $options[Scheduler::OPTION_RETRY] = $retry - 1;
                }
                $retryInterval = isset($options[Scheduler::OPTION_RETRY_INTERVAL])
                    ? max(0, (int) $options[Scheduler::OPTION_RETRY_INTERVAL])
                    : 0;
                $options[Scheduler::OPTION_AT] = time() + $retryInterval;

                $this->scheduler->addJob($job['class'], $data, $options);

                return;
            }

            // Preserve recurring-job behavior even when no retries remain.
            $interval = isset($options[Scheduler::OPTION_INTERVAL])
                ? (int) $options[Scheduler::OPTION_INTERVAL]
                : 0;

            if ($interval > 0) {
                $options[Scheduler::OPTION_AT] = time() + $interval;
                $this->scheduler->addJob($job['class'], $data, $options);
            } elseif ($interval <= -1) {
                unset($options[Scheduler::OPTION_AT]);
                $this->scheduler->addJob($job['class'], $data, $options);
            }
        } catch (\Throwable $e) {
            // Let a later orphan event retry if job creation itself failed.
            $collection->updateOne(
                [
                    '_id' => $job['_id'],
                    'orphan_reschedule_claimed' => true,
                ],
                ['$unset' => [
                    'reschedule_claimed' => '',
                    'orphan_reschedule_claimed' => '',
                ]]
            );

            throw $e;
        }
    }

    protected function sendMessage(int $type, array $message): bool
    {
        if (null === $this->events) {
            return false;
        }

        // Never send blocking (also called from a signal handler): these are informational
        // events for the queue process, if the event queue is full the event is dropped.
        // The application error handler turns every php warning (also with @) into an
        // ErrorException, msg_send() raises a warning if the queue is full (EAGAIN).
        // That must never terminate the worker manager.
        $errno = 0;

        try {
            $sent = msg_send(
                $this->events,
                $type,
                $message,
                true,
                false,
                $errno
            );
        } catch (\Throwable $e) {
            $sent = false;

            if (0 === $errno && false !== stripos($e->getMessage(), 'temporarily unavailable')) {
                $errno = defined('MSG_EAGAIN') ? MSG_EAGAIN : 11;
            }
        }

        if (!$sent) {
            $this->logger->warning(
                'failed to send worker-manager event, event dropped',
                [
                    'category' => get_class($this),
                    'type' => $type,
                    'errno' => $errno,
                ]
            );
        }

        return $sent;
    }

    /**
     * Touch the heartbeat file (used by the Kubernetes liveness probe).
     *
     * A manager which is blocked (e.g. in msg_send) stops updating the file.
     */
    protected function heartbeat(): void
    {
        $now = time();

        if ($now === $this->last_heartbeat) {
            return;
        }

        $this->last_heartbeat = $now;
        try {
            touch(sys_get_temp_dir().'/manager-alive');
        } catch (\Throwable $e) {
            // Heartbeat is diagnostics only and must never terminate the process
            // (a framework error handler may turn the touch() warning into an exception).
            // A stale heartbeat file makes the liveness probe fail instead.
        }
    }
}
