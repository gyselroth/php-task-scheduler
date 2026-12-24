<?php

declare(strict_types=1);

/**
 * TaskScheduler
 *
 * @author      gyselroth™  (http://www.gyselroth.com)
 * @copyright   Copryright (c) 2017-2026 gyselroth GmbH (https://gyselroth.com)
 * @license     MIT https://opensource.org/licenses/MIT
 */

namespace TaskScheduler\Testsuite\Mock;

use Exception;
use TaskScheduler\AbstractJob;
use TaskScheduler\Scheduler;

/**
 * Job which records its notifications and the status stored in the database at that time.
 */
class NotifyingJobMock extends AbstractJob
{
    /**
     * @var array<int, array<string, mixed>>
     */
    public $notifications = [];

    /**
     * @var Scheduler
     */
    private $testScheduler;

    /**
     * @var bool
     */
    private $fail;

    public function __construct(Scheduler $scheduler, bool $fail)
    {
        $this->testScheduler = $scheduler;
        $this->fail = $fail;
    }

    public function start(): bool
    {
        if ($this->fail) {
            throw new Exception('fail');
        }

        return true;
    }

    public function notification(int $status, array $job): void
    {
        $this->notifications[] = [
            'status' => $status,
            'job_status' => $job['status'],
            'has_ended' => !empty($job['ended']),
            'stored_status' => $this->testScheduler->getJob($job['_id'])->getStatus(),
        ];
    }
}
