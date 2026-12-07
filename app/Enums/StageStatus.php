<?php

namespace App\Enums;

enum StageStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';

    /**
     * A stage that is finished with the model and must never be paid for
     * again. Resuming a task skips straight past these.
     */
    public function isSettled(): bool
    {
        return $this === self::Done;
    }

    /**
     * A stage left `running` by a killed worker looks exactly like one in
     * flight. Only the clock tells them apart, which is why the resume
     * command compares `started_at` against the job timeout rather than
     * trusting the status.
     */
    public function mayBeStranded(): bool
    {
        return $this === self::Running;
    }
}
