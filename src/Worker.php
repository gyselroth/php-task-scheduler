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
use TaskScheduler\Exception\ChildJobFailure;
use TaskScheduler\Exception\InvalidJobException;
use TaskScheduler\Exception\JobTimeout;

class Worker
{
    use InjectTrait;

    /**
     * Scheduler.
     *
     * @var Scheduler
     */
    protected $scheduler;

    /**
     * Database.
     *
     * @var Database
     */
    protected $db;

    /**
     * Logger.
     *
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * Container.
     *
     * @var null|ContainerInterface
     */
    protected $container;

    /**
     * Local queue.
     *
     * @var array
     */
    protected $queue = [];

    /**
     * Current processing job.
     *
     * @var null|array
     */
    protected $current_job;

    /**
     * Process ID.
     *
     * @var int
     */
    protected $process;

    /**
     * Worker ID.
     *
     * @var ObjectId
     */
    protected $id;

    /**
     * SessionHandler.
     *
     * @var SessionHandler
     */
    protected $sessionHandler;

    /**
     * Only process jobs which have a parent.
     *
     * @var bool
     */
    protected $childJobsOnly = false;

    /**
     * Do not accept another job after a failed one.
     *
     * @var bool
     */
    protected $exitAfterFailure = false;

    /**
     * Whether a job failed on this worker.
     *
     * @var bool
     */
    protected $failed = false;

    /**
     * Init worker.
     */
    public function __construct(
        ObjectId $id,
        Scheduler $scheduler,
        Database $db,
        LoggerInterface $logger,
        ?ContainerInterface $container = null
    ) {
        $this->id = $id;
        $this->process = getmypid();
        $this->scheduler = $scheduler;
        $this->db = $db;
        $this->logger = $logger;
        $this->sessionHandler = new SessionHandler($this->db, $this->logger);
        $this->container = $container;
    }

    /**
     * Only process child jobs (jobs with a parent), see WorkerManager::needsChildWorker().
     */
    public function setChildJobsOnly(bool $childJobsOnly): self
    {
        $this->childJobsOnly = $childJobsOnly;

        return $this;
    }

    /**
     * Exit after a failed job. The manager kills a worker as soon as its job failed, another job which
     * was accepted in the meantime would be killed as well.
     */
    public function setExitAfterFailure(bool $exitAfterFailure): self
    {
        $this->exitAfterFailure = $exitAfterFailure;

        return $this;
    }

    /**
     * Handle worker timeout.
     */
    public function timeout(): ?ObjectId
    {
        if (null === $this->current_job) {
            $this->logger->debug(
                'reached worker timeout signal, no job is currently processing, ignore it',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                ]
            );

            return null;
        }

        $job = $this->current_job;
        $job['options'] = $this->normalizeJobOptions($job['options']);

        $this->logger->debug(
            'received timeout signal for current processing job ['.$job['_id'].']',
            [
                'category' => get_class($this),
                'pm' => $this->process,
            ]
        );

        $data = $job['data'] ?? [];
        $isChildJob = is_array($data)
            && array_key_exists('parent', $data)
            && null !== $data['parent'];

        /*
         * Only a root parent (a job without a parent of its own) ignores its
         * own timeout when it owns children. A child must still time out on
         * its own deadline even when it also has children of its own; its
         * parent will observe that terminal status after the sibling jobs
         * finish.
         */
        if (!$isChildJob && $this->hasChildJobs($job['_id'])) {
            pcntl_alarm(0);

            $this->logger->debug(
                'root parent job ['.$job['_id'].'] has child jobs; ignore its own timeout',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                ]
            );

            return null;
        }

        // Must happen before TIMEOUT is published, see processJob().
        $this->notifyJob($job, JobInterface::STATUS_TIMEOUT);

        // Child timeouts only affect that child. In particular, do not retry
        // the root job and do not propagate TIMEOUT to the parent or siblings.
        $newJob = null;
        if (!$isChildJob && 0 !== $job['options']['retry']) {
            // Standalone jobs retain their existing retry behaviour.
            if ($job['options']['retry'] > 0) {
                --$job['options']['retry'];
            }

            $job['options']['at'] = time() + $job['options']['retry_interval'];
            $newJob = $this->scheduler->addJob(
                $job['class'],
                $job['data'],
                $job['options']
            );
        }

        $this->updateJob($job, JobInterface::STATUS_TIMEOUT);
        $this->killProcess();

        return null !== $newJob ? $newJob->getId() : null;
    }

    /**
     * Start worker and process all jobs.
     */
    public function processAll(): void
    {
        $this->logger->info('start job listener', [
            'category' => get_class($this),
            'pm' => $this->process,
        ]);

        $this->catchSignal();

        $collection = $this->db->selectCollection(
            $this->scheduler->getJobQueue()
        );

        /*
         * IMPORTANT:
         *
         * Open the change stream BEFORE loading existing jobs.
         *
         * Otherwise a job inserted between find() and watch() can be
         * missed completely.
         */
        $cursorWatch = $collection->watch(
            [
                [
                    '$match' => [
                        'fullDocument.options.force_spawn' => false,
                        'fullDocument.worker' => null,
                        '$or' => [
                            [
                                'fullDocument.status' => JobInterface::STATUS_WAITING,
                            ],
                            [
                                'fullDocument.status' => JobInterface::STATUS_POSTPONED,
                            ],
                        ],
                    ],
                ],
            ],
            [
                'fullDocument' => 'updateLookup',
            ]
        );

        /*
         * Load jobs which already existed before the worker started.
         *
         * Duplicates between this query and the change stream are harmless
         * because collectJob() performs an atomic status/worker check.
         */
        $jobs = $collection->find(
            $this->getJobTypeFilter() + [
                // Postponed jobs are never owned by a worker, a worker which is still set is a leftover.
                '$or' => [
                    [
                        'status' => JobInterface::STATUS_WAITING,
                        'worker' => null,
                    ],
                    [
                        'status' => JobInterface::STATUS_POSTPONED,
                    ],
                ],
            ],
            [
                'limit' => 300,
                'typeMap' => Scheduler::TYPE_MAP,
            ]
        )->toArray();

        foreach ($jobs as $job) {
            $this->queueJob((array) $job);
        }

        // Safety net: the change stream is the only trigger to pick up jobs. A missed event
        // (reconnect, dropped message, more than 300 waiting jobs at startup) would leave a job
        // waiting forever, therefore look for stale jobs from time to time.
        $nextPoll = time() + random_int(30, 40);

        while ($this->loop()) {
            if ($this->exitAfterFailure && $this->failed) {
                return;
            }

            $this->processLocalQueue();

            if (time() >= $nextPoll) {
                $nextPoll = time() + random_int(30, 40);

                try {
                    $this->pollStaleJobs($collection);
                } catch (\Throwable $e) {
                    $this->logger->error(
                        'failed to poll stale jobs',
                        [
                            'category' => get_class($this),
                            'pm' => $this->process,
                            'exception' => $e,
                        ]
                    );
                }
            }

            try {
                if ($cursorWatch->valid()) {
                    $change = $cursorWatch->current();

                    if (null !== $change) {
                        $change = (array) $change;

                        if (isset($change['fullDocument'])) {
                            $this->queueJob(
                                (array) $change['fullDocument']
                            );
                        }
                    }

                    $cursorWatch->next();
                } else {
                    /*
                     * Change streams are tailable/awaitable cursors.
                     * Calling next() allows the driver to wait for new data.
                     */
                    $cursorWatch->next();
                }
            } catch (\Throwable $e) {
                $this->logger->error(
                    'failed processing MongoDB change stream',
                    [
                        'category' => get_class($this),
                        'pm' => $this->process,
                        'exception' => $e,
                    ]
                );

                usleep(100000);
            }
        }
    }

    /**
     * Look for jobs which should have been picked up already but were not.
     *
     * Only stale jobs are selected to keep the load low (many workers on many pods run this):
     *  - waiting jobs which are waiting for more than 60 seconds
     *  - postponed jobs which are overdue for more than 30 seconds and are not part of the local queue
     * Jobs are handed over to queueJob() like change stream events, collectJob() claims them
     * atomically so duplicates are harmless.
     */
    protected function pollStaleJobs($collection): void
    {
        $now = time();

        $jobs = $collection->find(
            $this->getJobTypeFilter() + [
                'options.force_spawn' => ['$ne' => true],
                // Postponed jobs are never owned by a worker, a worker which is still set is a leftover.
                '$or' => [
                    [
                        'status' => JobInterface::STATUS_WAITING,
                        'worker' => null,
                        'created' => ['$lt' => new UTCDateTime(($now - 60) * 1000)],
                    ],
                    [
                        'status' => JobInterface::STATUS_POSTPONED,
                        'options.at' => ['$lte' => $now - 30],
                    ],
                ],
            ],
            [
                'limit' => 50,
                'sort' => ['created' => 1],
                'typeMap' => Scheduler::TYPE_MAP,
            ]
        )->toArray();

        foreach ($jobs as $job) {
            $job = (array) $job;

            if (
                JobInterface::STATUS_POSTPONED === (int) ($job['status'] ?? -1)
                && isset($this->queue[(string) $job['_id']])
            ) {
                continue;
            }

            $this->logger->info(
                'poll found stale job ['.$job['_id'].'] with status ['.($job['status'] ?? '').']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                ]
            );

            $this->queueJob($job);
        }
    }

    /**
     * Query filter for the jobs this worker is allowed to process.
     */
    protected function getJobTypeFilter(): array
    {
        return $this->childJobsOnly ? ['data.parent' => ['$ne' => null]] : [];
    }

    /**
     * Process exactly one job.
     */
    public function processOne(ObjectId $id): void
    {
        $this->catchSignal();

        $this->logger->debug(
            'process job ['.$id.'] and exit',
            [
                'category' => get_class($this),
                'pm' => $this->process,
            ]
        );

        try {
            $job = $this->scheduler->getJob($id)->toArray();

            // processOne() is a single-pass worker: future jobs are marked
            // postponed by processJob() instead of blocking this call.
            if (
                in_array(
                    (int) $job['status'],
                    JobInterface::FAILED_JOBS,
                    true
                )
            ) {
                return;
            }

            $this->queueJob($job);
        } catch (\Throwable $e) {
            $this->logger->error(
                'failed process job ['.$id.']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                    'exception' => $e,
                ]
            );
        }
    }

    /**
     * Cleanup and exit.
     */
    public function cleanup(): ?ObjectId
    {
        $this->saveState();

        if (null === $this->current_job) {
            $this->logger->debug(
                'received cleanup call on worker ['.$this->id.'], no job is currently processing, exit now',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                ]
            );

            $this->exit();

            return null;
        }

        $job = $this->current_job;
        $job['options'] = $this->normalizeJobOptions($job['options']);

        $this->logger->debug(
            'received cleanup call on worker ['.$this->id.'], reschedule current processing job ['.$job['_id'].']',
            [
                'category' => get_class($this),
                'pm' => $this->process,
            ]
        );

        $this->updateJob($job, JobInterface::STATUS_CANCELED);
        $this->updateChildJobs($job, JobInterface::STATUS_CANCELED);

        $options = $job['options'];
        $options['at'] = 0;

        $newJob = $this->scheduler->addJob(
            $job['class'],
            $job['data'],
            $options
        );

        $this->exit();

        return $newJob->getId();
    }

    /**
     * Determine whether a job owns at least one child job.
     */
    protected function hasChildJobs(ObjectId $jobId): bool
    {
        foreach ($this->scheduler->getChildProcs($jobId) as $childJob) {
            return true;
        }

        return false;
    }

    /**
     * Save local queue.
     */
    protected function saveState(): self
    {
        if (empty($this->queue)) {
            return $this;
        }

        $session = $this->sessionHandler->getSession();
        $session->startTransaction(
            $this->sessionHandler->getOptions()
        );

        try {
            foreach ($this->queue as $job) {
                $this->db
                    ->selectCollection($this->scheduler->getJobQueue())
                    ->updateOne(
                        ['_id' => $job['_id']],
                        ['$setOnInsert' => $job],
                        ['upsert' => true, 'session' => $session]
                    );
            }

            $session->commitTransaction();
        } catch (\Throwable $e) {
            try {
                $session->abortTransaction();
            } catch (\Throwable $ignored) {
            }

            $this->logger->error(
                'failed to save local worker queue',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                    'exception' => $e,
                ]
            );
        }

        return $this;
    }

    /**
     * Catch signals.
     */
    protected function catchSignal(): self
    {
        pcntl_async_signals(true);

        pcntl_signal(SIGTERM, [$this, 'cleanup']);
        pcntl_signal(SIGINT, [$this, 'cleanup']);
        pcntl_signal(SIGALRM, [$this, 'timeout']);

        return $this;
    }

    /**
     * Queue job.
     */
    protected function queueJob(array $job): bool
    {
        if (
            !isset($job['_id'], $job['status'])
            || !isset($job['options'])
        ) {
            return false;
        }

        if ($this->exitAfterFailure && $this->failed) {
            return false;
        }

        // $job['data'] is an array or a BSON document (change stream)
        if ($this->childJobsOnly && !isset($job['data']['parent'])) {
            return false;
        }

        // A failed parent status must not block its remaining child jobs.
        // Child failures (including orphaned children) are recorded on the parent,
        // while sibling jobs continue through the normal queue lifecycle.

        $this->logger->debug(
            'queue job ['.$job['_id'].'] in queue with status ['.$job['status'].']',
            [
                'category' => get_class($this),
                'pm' => $this->process,
            ]
        );

        if (
            true === $this->collectJob(
                $job,
                JobInterface::STATUS_PROCESSING
            )
        ) {
            $this->scheduler->emitEvent(
                $this->scheduler->getJob($job['_id'])
            );

            $this->processJob($job);

            /*
             * processJob() may have changed the job considerably.
             * Always re-read it before emitting the final event.
             */
            try {
                $this->scheduler->emitEvent(
                    $this->scheduler->getJob($job['_id'])
                );
            } catch (\Throwable $e) {
                $this->logger->warning(
                    'failed to emit final event for job ['.$job['_id'].']',
                    [
                        'category' => get_class($this),
                        'pm' => $this->process,
                        'exception' => $e,
                    ]
                );
            }

            return true;
        }

        if (
            JobInterface::STATUS_POSTPONED === (int) $job['status']
        ) {
            try {
                $this->scheduler->emitEvent(
                    $this->scheduler->getJob($job['_id'])
                );
            } catch (\Throwable $e) {
                $this->logger->warning(
                    'failed to emit postponed event for job ['.$job['_id'].']',
                    [
                        'category' => get_class($this),
                        'pm' => $this->process,
                        'exception' => $e,
                    ]
                );
            }

            $queueKey = (string) $job['_id'];
            // Preserve an existing local snapshot. In particular, tests and
            // the worker wake-up path may update the local due time while the
            // persisted document still contains its original future timestamp.
            if (!isset($this->queue[$queueKey])) {
                $this->queue[$queueKey] = $job;
            }
        }

        return true;
    }

    /**
     * Collect job atomically.
     */
    protected function collectJob(
        array $job,
        int $status,
        int $from_status = JobInterface::STATUS_WAITING
    ): bool {
        $this->logger->debug(
            'try to collect job ['.$job['_id'].'] with status ['.$from_status.'] by worker ['.$this->id.']',
            [
                'category' => get_class($this),
                'pm' => $this->process,
            ]
        );

        $set = [
            'status' => $status,
        ];

        if (JobInterface::STATUS_PROCESSING === $status) {
            $timestamp = new UTCDateTime();

            $set['started'] = $timestamp;
            $set['alive'] = $timestamp;
            $set['worker'] = $this->id;
        }

        $session = $this->sessionHandler->getSession();
        $session->startTransaction(
            $this->sessionHandler->getOptions()
        );

        try {
            $result = $this->db
                ->{$this->scheduler->getJobQueue()}
                ->updateOne(
                    [
                        '_id' => $job['_id'],
                        'status' => $from_status,
                        '$or' => [
                            ['worker' => null],
                            ['worker' => ['$exists' => false]],
                            [
                                'worker' => $this->id,
                            ],
                        ],
                    ],
                    [
                        '$set' => $set,
                    ],
                    ['session' => $session]
                );

            $session->commitTransaction();
        } catch (\Throwable $e) {
            try {
                $session->abortTransaction();
            } catch (\Throwable $ignored) {
            }

            // A write conflict is expected if several workers (on several pods) try to claim the
            // same job at the same time. Only one wins, the others are not an error.
            $expected = 112 === (int) $e->getCode()
                || (
                    $e instanceof \MongoDB\Driver\Exception\RuntimeException
                    && $e->hasErrorLabel('TransientTransactionError')
                );

            if ($expected) {
                $this->logger->debug(
                    'job ['.$job['_id'].'] was claimed by another worker (write conflict)',
                    [
                        'category' => get_class($this),
                        'pm' => $this->process,
                    ]
                );

                return false;
            }

            $this->logger->error(
                'failed to collect job ['.$job['_id'].']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                    'exception' => $e,
                ]
            );

            return false;
        }

        return 1 === $result->getModifiedCount();
    }

    /**
     * Update job status.
     */
    protected function updateJob(array $job, int $status): bool
    {
        $set = [
            'status' => $status,
        ];

        // Release the job together with the status change. If the worker gets killed before
        // removeWorker(), the job would stay assigned to a worker which does not exist anymore.
        if (JobInterface::STATUS_POSTPONED === $status) {
            $set['worker'] = null;
        }

        if ($status >= JobInterface::STATUS_DONE) {
            $set['ended'] = new UTCDateTime();

            if (isset($job['progress'])) {
                $set['progress'] = 100.0;
            }
        }

        /*
         * Restrict changes to non-terminal jobs. Jobs passed to this method
         * can be stale local queue snapshots (for example, still marked as
         * WAITING even though collectJob() has claimed them in MongoDB).
         * Permit unassigned jobs for explicit lifecycle operations, but do
         * not let this worker alter a job owned by a different worker.
         */
        $filter = [
            '_id' => $job['_id'],
            'status' => ['$in' => JobInterface::PENDING_JOBS],
            '$or' => [
                ['worker' => $this->id],
                ['worker' => null],
                ['worker' => ['$exists' => false]],
            ],
        ];

        $session = $this->sessionHandler->getSession();
        $session->startTransaction(
            $this->sessionHandler->getOptions()
        );

        try {
            $result = $this->db
                ->{$this->scheduler->getJobQueue()}
                ->updateOne(
                    $filter,
                    ['$set' => $set],
                    ['session' => $session]
                );

            $session->commitTransaction();
        } catch (\Throwable $e) {
            try {
                $session->abortTransaction();
            } catch (\Throwable $ignored) {
            }

            $this->logger->error(
                'failed to update job ['.$job['_id'].']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                    'exception' => $e,
                ]
            );

            return false;
        }

        if (0 === $result->getModifiedCount()) {
            $this->logger->warning(
                'job ['.$job['_id'].'] was not updated because it is no longer owned by worker ['.$this->id.']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                ]
            );

            return false;
        }

        /*
         * Notifications happen AFTER the database transaction.
         *
         * An external notification cannot be rolled back together with
         * MongoDB, so it must not execute inside the transaction.
         */
        $this->notifyJob($job, $status);

        return true;
    }

    /**
     * Send job notification.
     */
    protected function notifyJob(array $job, int $status): void
    {
        // Child jobs do not emit notifications. This applies to nested children
        // as well; standalone jobs and parent jobs remain eligible.
        if (isset($job['data']['parent'])) {
            return;
        }

        if (null === $this->container) {
            return;
        }

        try {
            $instance = $this->container->get($job['class']);

            if (!method_exists($instance, 'notification')) {
                return;
            }

            $liveJob = $this->scheduler
                ->getJob($job['_id'])
                ->toArray();

            if (isset($liveJob['notification_sent'])) {
                return;
            }

            // Failures are notified before the terminal status is stored. Pass
            // the job as it will look like afterwards.
            $liveJob['status'] = $status;

            if ($status >= JobInterface::STATUS_DONE && empty($liveJob['ended'])) {
                $liveJob['ended'] = new UTCDateTime();
            }

            // Sending may take a while, do not let the orphan recovery take
            // over the job in the meantime.
            $this->db
                ->{$this->scheduler->getJobQueue()}
                ->updateOne(
                    [
                        '_id' => $job['_id'],
                        'status' => JobInterface::STATUS_PROCESSING,
                        'worker' => $this->id,
                    ],
                    ['$set' => ['alive' => new UTCDateTime()]]
                );

            $instance->notification($status, $liveJob);

            $this->db
                ->{$this->scheduler->getJobQueue()}
                ->updateOne(
                    [
                        '_id' => $job['_id'],
                        'notification_sent' => [
                            '$exists' => false,
                        ],
                    ],
                    [
                        '$set' => [
                            'notification_sent' => true,
                        ],
                    ]
                );
        } catch (\Throwable $e) {
            $this->logger->error(
                'failed to send notification for job ['.$job['_id'].']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                    'exception' => $e,
                ]
            );
        }
    }

    /**
     * Update child jobs.
     */
    protected function updateChildJobs(array $job, int $status): bool
    {
        // Do not touch jobs which are already terminal.
        $filter = [
            'data.parent' => $job['_id'],
            'status' => [
                '$in' => [
                    JobInterface::STATUS_WAITING,
                    JobInterface::STATUS_POSTPONED,
                    JobInterface::STATUS_PROCESSING,
                ],
            ],
        ];

        $set = [
            'status' => $status,
            'ended' => new UTCDateTime(),
        ];

        $session = $this->sessionHandler->getSession();
        $session->startTransaction(
            $this->sessionHandler->getOptions()
        );

        try {
            $result = $this->db
                ->{$this->scheduler->getJobQueue()}
                ->updateMany(
                    $filter,
                    ['$set' => $set],
                    ['session' => $session]
                );

            $session->commitTransaction();
        } catch (\Throwable $e) {
            try {
                $session->abortTransaction();
            } catch (\Throwable $ignored) {
            }

            $this->logger->error(
                'failed to update child jobs for parent ['.$job['_id'].']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                    'exception' => $e,
                ]
            );

            return false;
        }

        return $result->isAcknowledged();
    }

    /**
     * Check local queue for postponed jobs.
     */
    protected function processLocalQueue(): bool
    {
        if (empty($this->queue)) {
            return true;
        }

        $now = time();

        foreach ($this->queue as $key => $job) {
            try {
                if (
                    !isset($job['options']['at'])
                    || $job['options']['at'] > $now
                ) {
                    continue;
                }

                /*
                 * Only move a postponed job back to waiting while its status
                 * is still POSTPONED. The status predicate is the atomic guard:
                 * a worker claiming the job changes that status to PROCESSING.
                 */
                $result = $this->db
                    ->{$this->scheduler->getJobQueue()}
                    ->updateOne(
                        [
                            '_id' => $job['_id'],
                            'status' => JobInterface::STATUS_POSTPONED,
                        ],
                        [
                            '$set' => [
                                'status' => JobInterface::STATUS_WAITING,
                                'worker' => null,
                            ],
                        ]
                    );

                unset($this->queue[$key]);

                if (1 === $result->getModifiedCount()) {
                    $this->logger->info(
                        'set job status of job ['.$job['_id'].'] to waiting',
                        [
                            'category' => get_class($this),
                            'pm' => $this->process,
                        ]
                    );

                    /*
                     * In processAll(), the MongoDB change stream will pick
                     * this up again.
                     *
                     * For processOne(), there is no change stream, therefore
                     * execute the job directly.
                     */
                    if (
                        !isset($job['options']['force_spawn'])
                        || false === $job['options']['force_spawn']
                    ) {
                        // Keep the local queue's due timestamp. The database
                        // options may still contain the original future time
                        // (for example after a local queue wake-up), and
                        // re-reading them would postpone the job again.
                        $job['status'] = JobInterface::STATUS_WAITING;
                        $job['worker'] = null;
                        $this->queueJob($job);
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->error(
                    'failed to process postponed job ['.$job['_id'].']',
                    [
                        'category' => get_class($this),
                        'pm' => $this->process,
                        'exception' => $e,
                    ]
                );
            }
        }

        return true;
    }

    /**
     * Normalize MongoDB/mock document options to a plain PHP array.
     *
     * Some MongoDB implementations return options as traversable documents,
     * while Scheduler::addJob() requires an array.
     */
    protected function normalizeJobOptions($options): array
    {
        if (is_array($options)) {
            return $options;
        }

        if ($options instanceof \Traversable) {
            return iterator_to_array($options);
        }

        if (is_object($options)) {
            return get_object_vars($options);
        }

        throw new \UnexpectedValueException('job options must be an array or document');
    }

    /**
     * Read the original retry limit from the job payload's options.retry.
     * Job data can be represented as arrays or BSON/stdClass-like documents.
     */
    protected function getConfiguredRetryFromData($data): ?int
    {
        if ($data instanceof \Traversable) {
            $data = iterator_to_array($data);
        } elseif (is_object($data)) {
            $data = get_object_vars($data);
        }

        if (!is_array($data) || !array_key_exists('options', $data)) {
            return null;
        }

        $options = $data['options'];
        if ($options instanceof \Traversable) {
            $options = iterator_to_array($options);
        } elseif (is_object($options)) {
            $options = get_object_vars($options);
        }

        if (!is_array($options) || !array_key_exists(Scheduler::OPTION_RETRY, $options)) {
            return null;
        }

        $retry = $options[Scheduler::OPTION_RETRY];
        if (is_int($retry)) {
            return $retry >= -1 ? $retry : null;
        }

        if (is_string($retry) && preg_match('/^-?\d+$/', $retry)) {
            $retry = (int) $retry;

            return $retry >= -1 ? $retry : null;
        }

        return null;
    }

    /**
     * Atomically claim retry scheduling for a failed job.
     *
     * The queue's orphan scanner and the worker can observe the same failure
     * concurrently. They must share one claim on the original job, otherwise
     * each path can create its own retry and leave duplicate POSTPONED jobs.
     */
    protected function claimReschedule(array $job): bool
    {
        $result = $this->db->{$this->scheduler->getJobQueue()}->updateOne(
            [
                '_id' => $job['_id'],
                'status' => ['$in' => JobInterface::PENDING_JOBS],
                'reschedule_claimed' => ['$ne' => true],
                'orphan_reschedule_claimed' => ['$ne' => true],
            ],
            ['$set' => ['reschedule_claimed' => true]]
        );

        return 1 === $result->getModifiedCount();
    }

    /**
     * Claim retry scheduling for a parent that timed out while waiting for
     * its children. This uses a timeout-specific claim: the orphan-recovery
     * path may have left the generic reschedule claim behind, which must not
     * suppress the retry for a completed child-timeout failure.
     */
    protected function claimTimeoutRetry(array $job): bool
    {
        $result = $this->db->{$this->scheduler->getJobQueue()}->updateOne(
            [
                '_id' => $job['_id'],
                'status' => JobInterface::STATUS_PROCESSING,
                'timeout_retry_claimed' => ['$ne' => true],
            ],
            ['$set' => ['timeout_retry_claimed' => true]]
        );

        return 1 === $result->getModifiedCount();
    }

    /**
     * Process job.
     */

    /**
     * A retry is a new attempt. Allow its parent to emit a fresh terminal
     * notification when the retried child fails or times out again.
     */
    protected function resetParentNotificationForRetry(array $job): void
    {
        $parentId = $job['data']['parent'] ?? null;
        if (null === $parentId) {
            return;
        }

        $this->db->{$this->scheduler->getJobQueue()}->updateOne(
            ['_id' => $parentId],
            ['$unset' => ['notification_sent' => '']]
        );
    }

    /**
     * A parent notification belongs to one execution attempt, not to the
     * lifetime of a recurring/retried job. Clear any stale marker immediately
     * before starting a new attempt (after the postponed check).
     */
    protected function resetNotificationSentForJobStart(array $job): void
    {
        $result = $this->db->{$this->scheduler->getJobQueue()}->updateOne(
            ['_id' => $job['_id']],
            ['$unset' => ['notification_sent' => '']]
        );

        unset($job['notification_sent']);

        $this->logger->debug(
            'reset notification_sent before starting job ['.$job['_id'].']',
            [
                'category' => get_class($this),
                'pm' => $this->process,
                'modified' => $result->getModifiedCount(),
            ]
        );
    }

    protected function processJob(array $job): ObjectId
    {
        $job['options'] = $this->normalizeJobOptions($job['options']);
        $now = time();
        $jobStartTime = $now;

        if ($job['options']['at'] > $now) {
            $this->updateJob(
                $job,
                JobInterface::STATUS_POSTPONED
            );

            $job['status'] = JobInterface::STATUS_POSTPONED;

            $this->queue[(string) $job['_id']] = $job;

            $this->logger->debug(
                'execution of job ['.$job['_id'].'] ['.$job['class'].'] is postponed at ['.$job['options']['at'].']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                ]
            );

            $this->removeWorker($job);

            return $job['_id'];
        }

        // Clear stale notification state for this new execution attempt.
        // In particular, retry parents must not inherit notification_sent
        // from a previous failed/timeout attempt.
        $this->resetNotificationSentForJobStart($job);
        unset($job['notification_sent']);

        $this->logger->debug(
            'execute job ['.$job['_id'].'] ['.$job['class'].'] on worker ['.$this->id.']',
            [
                'category' => get_class($this),
                'pm' => $this->process,
                'options' => $job['options'],
                'params' => $job['data'],
            ]
        );

        $this->current_job = $job;

        $timeout = (int) ($job['options']['timeout'] ?? 0);

        /*
         * Some callers create child jobs with the scheduler-level timeout
         * disabled (options.timeout = 0), while retaining the configured
         * timeout in the payload (data.options.timeout). In that case the
         * child would never receive SIGALRM, so Worker::timeout() could not
         * mark it as timed out. Keep the scheduler option authoritative when
         * it is positive; only use the payload timeout as a fallback for
         * child jobs whose scheduler-level timeout is disabled.
         */
        if (
            $timeout <= 0
            && isset($job['data']['parent'])
        ) {
            $data = $job['data'];
            if ($data instanceof \Traversable) {
                $data = iterator_to_array($data);
            } elseif (is_object($data)) {
                $data = get_object_vars($data);
            }

            if (is_array($data) && isset($data['options'])) {
                $dataOptions = $data['options'];
                if ($dataOptions instanceof \Traversable) {
                    $dataOptions = iterator_to_array($dataOptions);
                } elseif (is_object($dataOptions)) {
                    $dataOptions = get_object_vars($dataOptions);
                }

                if (is_array($dataOptions)) {
                    $timeout = (int) ($dataOptions['timeout'] ?? 0);
                }
            }
        }

        if ($timeout > 0) {
            $this->logger->debug(
                'arm timeout ['.$timeout.'s] for job ['.$job['_id'].']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                ]
            );
            pcntl_alarm($timeout);
        }

        try {
            $this->executeJob($job);
            $this->current_job = null;
        } catch (JobTimeout $e) {
            pcntl_alarm(0);
            $this->failed = true;

            /*
             * checkChildJobs() throws JobTimeout only after all children have
             * reached terminal states and at least one child timed out. A
             * parent timeout is still a failed attempt and must use the same
             * retry policy as other execution failures. Schedule the retry
             * before publishing TIMEOUT because the manager may terminate the
             * worker as soon as it observes that terminal status.
             */
            $retryConfigured = 0 !== (int) ($job['options']['retry'] ?? 0);
            $retryClaimed = $retryConfigured && $this->claimTimeoutRetry($job);

            if ($retryClaimed) {
                if ($job['options']['retry'] > 0) {
                    --$job['options']['retry'];
                }

                $job['options']['at'] =
                    time() + $job['options']['retry_interval'];

                try {
                    $this->resetParentNotificationForRetry($job);
                    $this->scheduler->addJob(
                        $job['class'],
                        $job['data'],
                        $job['options']
                    );
                } catch (\Throwable $scheduleException) {
                    $this->db->{$this->scheduler->getJobQueue()}->updateOne(
                        [
                            '_id' => $job['_id'],
                            'reschedule_claimed' => true,
                        ],
                        ['$unset' => ['reschedule_claimed' => '']]
                    );

                    $this->logger->error(
                        'failed to schedule retry for timed out job ['.$job['_id'].']',
                        [
                            'category' => get_class($this),
                            'pm' => $this->process,
                            'exception' => $scheduleException,
                        ]
                    );
                }
            }

            if ($retryConfigured && !$retryClaimed) {
                $this->logger->warning(
                    'retry for timed out job ['.$job['_id'].'] was not scheduled because the timeout retry claim could not be acquired',
                    [
                        'category' => get_class($this),
                        'pm' => $this->process,
                        'retry' => $job['options']['retry'] ?? 0,
                    ]
                );
            } elseif (!$retryConfigured) {
                $this->logger->debug(
                    'no retry configured for timed out job ['.$job['_id'].']',
                    ['category' => get_class($this), 'pm' => $this->process]
                );
            }

            /*
             * Child timeout aggregation reaches this catch only after
             * checkChildJobs() has confirmed that all children are terminal.
             * Send the parent notification before publishing TIMEOUT: the
             * WorkerManager may terminate this worker as soon as it observes
             * the terminal status change. notifyJob() itself skips ordinary
             * child jobs and honors notification_sent.
             */
            $this->notifyJob($job, JobInterface::STATUS_TIMEOUT);

            $this->updateJob($job, JobInterface::STATUS_TIMEOUT);
            $this->current_job = null;

            return $job['_id'];
        } catch (\Throwable $e) {
            pcntl_alarm(0);
            $this->failed = true;

            $this->logger->error(
                'failed execute job ['.$job['_id'].'] of type ['.$job['class'].'] on worker ['.$this->id.']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                    'exception' => $e,
                ]
            );

            /*
             * Send the notification before publishing the FAILED state, for
             * every kind of failure: WorkerManager reacts to the terminal
             * status change with a SIGKILL, a notification which is sent
             * afterwards (updateJob()) is killed halfway.
             *
             * It is also sent before the retry gets created: if this worker is
             * terminated or considered orphaned while the notification is
             * sent, the recovery path reschedules the job and there is no
             * second retry.
             *
             * notifyJob() is idempotent via notification_sent, so the hook in
             * updateJob() can remain in place.
             */
            $this->notifyJob($job, JobInterface::STATUS_FAILED);

            /*
             * Create the retry before publishing the FAILED state. The worker
             * manager reacts to FAILED change-stream events by terminating the
             * worker. If FAILED is written first, the manager can SIGKILL this
             * process before addJob() has created the retry.
             */
            $newJob = null;
            if (
                0 !== $job['options']['retry']
                && $this->claimReschedule($job)
            ) {
                if ($job['options']['retry'] > 0) {
                    --$job['options']['retry'];
                }

                $job['options']['at'] =
                    time() + $job['options']['retry_interval'];

                try {
                    $this->resetParentNotificationForRetry($job);
                    $newJob = $this->scheduler->addJob(
                        $job['class'],
                        $job['data'],
                        $job['options']
                    );
                } catch (\Throwable $scheduleException) {
                    // Release the shared claim when inserting the replacement
                    // failed, so the orphan-recovery path can retry scheduling.
                    $this->db->{$this->scheduler->getJobQueue()}->updateOne(
                        [
                            '_id' => $job['_id'],
                            'reschedule_claimed' => true,
                        ],
                        ['$unset' => ['reschedule_claimed' => '']]
                    );

                    throw $scheduleException;
                }
            }

            /*
             * A failed child must fail its parent, but it must not cancel
             * the parent's other children. Those siblings are independent
             * queue entries and must be allowed to finish normally.
             * Other parent failures retain the existing cascade behaviour.
             *
             * The cascade must run before FAILED is published for the parent,
             * otherwise WorkerManager may kill this worker first and the
             * child jobs would stay pending.
             */
            if (!$e instanceof ChildJobFailure) {
                $this->updateChildJobs(
                    $job,
                    JobInterface::STATUS_FAILED
                );
            }

            $this->updateJob(
                $job,
                JobInterface::STATUS_FAILED
            );

            $this->current_job = null;

            return null !== $newJob ? $newJob->getId() : $job['_id'];
        }

        pcntl_alarm(0);

        // A successful run resets the retry budget for the next scheduled
        // occurrence from the original configuration stored in data.options.retry.
        $configuredRetry = $this->getConfiguredRetryFromData($job['data'] ?? null);
        if (null !== $configuredRetry) {
            $job['options'][Scheduler::OPTION_RETRY] = $configuredRetry;
        }

        if ($job['options']['interval'] > 0) {
            $intervalReference =
                (
                    !isset($job['options']['interval_reference'])
                    || 'end' === $job['options']['interval_reference']
                )
                    ? time()
                    : $jobStartTime;

            $job['options']['at'] =
                $intervalReference + $job['options']['interval'];

            $newJob = $this->scheduler->addJob(
                $job['class'],
                $job['data'],
                $job['options']
            );

            return $newJob->getId();
        }

        if ($job['options']['interval'] <= -1) {
            unset($job['options']['at']);

            $newJob = $this->scheduler->addJob(
                $job['class'],
                $job['data'],
                $job['options']
            );

            return $newJob->getId();
        }

        return $job['_id'];
    }

    /**
     * Execute job.
     */
    protected function executeJob(array $job): bool
    {
        if (!class_exists($job['class'])) {
            throw new InvalidJobException('job class ['.$job['class'].'] does not exist');
        }

        if (null === $this->container) {
            $instance = new $job['class']();
        } else {
            $instance = $this->container->get($job['class']);
        }

        if (!($instance instanceof JobInterface)) {
            throw new InvalidJobException('job must implement JobInterface');
        }

        $result = $instance
            ->setData($job['data'])
            ->setId($job['_id'])
            ->setScheduler($this->scheduler)
            ->start();

        unset($instance);

        /*
         * The interface explicitly declares start(): bool.
         * A false return value must not silently become DONE.
         */
        if (false === $result) {
            throw new InvalidJobException('job ['.$job['class'].'] returned false from start()');
        }

        $this->checkChildJobs($job['_id']);

        return $this->updateJob(
            $job,
            JobInterface::STATUS_DONE
        );
    }

    /**
     * Kill process.
     */
    protected function killProcess(): void
    {
        $this->current_job = null;

        posix_kill(
            $this->process,
            SIGTERM
        );
    }

    /**
     * Check child jobs.
     */
    protected function checkChildJobs(ObjectId $jobId): void
    {
        /*
         * Keep the parent in PROCESSING while siblings finish. Query MongoDB
         * directly on every pass (rather than relying on Process instances)
         * and refresh the parent's heartbeat while waiting. Without the
         * heartbeat, orphan recovery can incorrectly classify this still-live
         * parent as orphaned because it is waiting for its children.
         */
        $collection = $this->db->selectCollection(
            $this->scheduler->getJobQueue()
        );
        $failedStatus = null;

        do {
            $hasActiveChildren = false;
            $failedStatus = null;

            $children = $collection->find(
                ['data.parent' => $jobId],
                ['projection' => ['status' => 1]]
            );

            foreach ($children as $child) {
                $status = (int) $child['status'];

                if (in_array($status, JobInterface::PENDING_JOBS, true)) {
                    $hasActiveChildren = true;

                    continue;
                }

                if (
                    null === $failedStatus
                    && in_array($status, JobInterface::FAILED_JOBS, true)
                ) {
                    $failedStatus = $status;
                }
            }

            if ($hasActiveChildren) {
                // Keep the parent alive while it waits; this prevents the
                // orphan scanner from racing with the child completion flow.
                $collection->updateOne(
                    [
                        '_id' => $jobId,
                        'status' => JobInterface::STATUS_PROCESSING,
                        'worker' => $this->id,
                    ],
                    ['$set' => ['alive' => new \MongoDB\BSON\UTCDateTime()]]
                );

                usleep(100000);
            }
        } while ($hasActiveChildren);

        if (null !== $failedStatus) {
            if (JobInterface::STATUS_TIMEOUT === $failedStatus) {
                throw new JobTimeout('child job timed out');
            }

            throw new ChildJobFailure('child job failed or was canceled');
        }
    }

    /**
     * Remove worker from job.
     */
    protected function removeWorker(array $job): void
    {
        $session = $this->sessionHandler->getSession();
        $session->startTransaction(
            $this->sessionHandler->getOptions()
        );

        try {
            $result = $this->db
                ->{$this->scheduler->getJobQueue()}
                ->updateOne(
                    [
                        '_id' => $job['_id'],
                        'worker' => $this->id,
                        'status' => JobInterface::STATUS_POSTPONED,
                    ],
                    [
                        '$set' => [
                            'worker' => null,
                        ],
                    ],
                    ['session' => $session]
                );

            $session->commitTransaction();
        } catch (\Throwable $e) {
            try {
                $session->abortTransaction();
            } catch (\Throwable $ignored) {
            }

            $this->logger->error(
                'failed to remove worker from job ['.$job['_id'].']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                    'exception' => $e,
                ]
            );

            return;
        }

        if ($result->getModifiedCount() >= 1) {
            $this->logger->debug(
                'removed worker of job ['.$job['_id'].']',
                [
                    'category' => get_class($this),
                    'pm' => $this->process,
                ]
            );
        }
    }
}
