<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Common\Clock;
use App\Common\Database\Connection;
use App\Common\Database\Migrator;
use App\Common\Jobs\JobHandler;
use App\Common\Jobs\Queue;
use App\Common\Jobs\Worker;
use App\Kernel;
use PDO;
use PHPUnit\Framework\TestCase;

final class QueueTest extends TestCase
{
    private PDO $pdo;
    private Clock $clock;
    private Queue $queue;

    protected function setUp(): void
    {
        $this->pdo = Connection::memory();
        (new Migrator($this->pdo, Kernel::ROOT . '/database/migrations'))->migrate();
        $this->clock = new Clock();
        $this->clock->freeze('2027-01-15 08:00:00');
        $this->queue = new Queue($this->pdo, $this->clock);
    }

    public function testReservesDueJobsInOrderAndOnlyOnce(): void
    {
        $a = $this->queue->push('mail', ['to' => 'a']);
        $this->queue->push('mail', ['to' => 'later'], delay: '+5 minutes');
        $b = $this->queue->push('mail', ['to' => 'b']);

        self::assertSame($a, $this->queue->reserve()['id']);
        self::assertSame($b, $this->queue->reserve()['id']);
        self::assertNull($this->queue->reserve(), 'la tâche différée n\'est pas encore due');

        $this->clock->advance('+6 minutes');
        self::assertSame(['to' => 'later'], $this->queue->reserve()['payload']);
    }

    public function testStaleReservationIsGivenBack(): void
    {
        $id = $this->queue->push('import');
        self::assertSame($id, $this->queue->reserve()['id']);
        self::assertNull($this->queue->reserve());

        $this->clock->advance('+11 minutes');
        self::assertSame($id, $this->queue->reserve()['id']);
    }

    public function testFailureRetriesWithBackoffThenGivesUp(): void
    {
        $this->queue->push('flaky', maxAttempts: 2);
        $handlers = ['flaky' => new class implements JobHandler {
            public function handle(array $payload): void
            {
                throw new \RuntimeException('injoignable');
            }
        }];
        $worker = new Worker($this->queue, $handlers);

        self::assertSame(['done' => 0, 'failed' => 1], $worker->run());
        self::assertSame(['done' => 0, 'failed' => 0], $worker->run(), 'nouvel essai seulement après le délai');

        $this->clock->advance('+2 minutes');
        self::assertSame(['done' => 0, 'failed' => 1], $worker->run());
        $this->clock->advance('+1 hour');
        self::assertSame(['done' => 0, 'failed' => 0], $worker->run(), 'abandon après le nombre maximal d\'essais');

        $row = $this->pdo->query('SELECT attempts, failed_at, last_error FROM jobs')->fetch();
        self::assertSame(2, (int) $row['attempts']);
        self::assertNotNull($row['failed_at']);
        self::assertStringContainsString('injoignable', $row['last_error']);
    }

    public function testWorkerRunsHandlersAndMarksThemDone(): void
    {
        $seen = new \ArrayObject();
        $this->queue->push('note', ['n' => 1]);
        $this->queue->push('note', ['n' => 2]);
        $handler = new class ($seen) implements JobHandler {
            public function __construct(private \ArrayObject $seen)
            {
            }

            public function handle(array $payload): void
            {
                $this->seen->append($payload['n']);
            }
        };

        $result = (new Worker($this->queue, ['note' => fn () => $handler]))->run();

        self::assertSame(['done' => 2, 'failed' => 0], $result);
        self::assertSame([1, 2], $seen->getArrayCopy());
        self::assertSame(0, $this->queue->pending());
    }

    public function testUnknownHandlerFailsTheJob(): void
    {
        $this->queue->push('inconnu', maxAttempts: 1);

        self::assertSame(['done' => 0, 'failed' => 1], (new Worker($this->queue, []))->run());
    }
}
