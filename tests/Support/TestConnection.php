<?php

declare(strict_types=1);

namespace PaymentPosting\Tests\Support;

use Closure;
use PDO;
use PDOException;

/** Real MySQL connection with fault injection at the commit boundary. */
final class TestConnection extends PDO
{
    public int $attempts = 0;
    public int $deadlocks = 0;
    public bool $loseCommitReply = false;
    public bool $disconnectBeforeCommit = false;
    /** @var null|Closure():void */
    public ?Closure $inspectBeforeRollback = null;

    public function beginTransaction(): bool
    {
        ++$this->attempts;

        return parent::beginTransaction();
    }

    public function commit(): bool
    {
        if ($this->inspectBeforeRollback !== null) {
            ($this->inspectBeforeRollback)();
            $this->rollBack();

            return false;
        }
        if ($this->deadlocks > 0) {
            --$this->deadlocks;
            $failure = new PDOException('Injected deadlock');
            $failure->errorInfo = ['40001', 1213, 'Injected deadlock'];
            throw $failure;
        }
        if ($this->disconnectBeforeCommit) {
            $id = (int) $this->select("SELECT CONNECTION_ID()")->fetchColumn();
            Database::connect()->exec("KILL CONNECTION $id");
        }
        $result = parent::commit();
        if ($this->loseCommitReply) {
            $failure = new PDOException('Lost commit response');
            $failure->errorInfo = ['HY000', 2013, 'Lost commit response'];
            throw $failure;
        }

        return $result;
    }

    public function select(string $sql): \PDOStatement
    {
        return $this->query($sql) ?: throw new \RuntimeException('Query failed');
    }
}
