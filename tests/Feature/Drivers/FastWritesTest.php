<?php

declare(strict_types=1);

namespace Ipsocode\Auditing\Tests\Feature\Drivers;

use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Ipsocode\Auditing\Drivers\AuditDetails;
use Ipsocode\Auditing\Exceptions\AuditingException;
use Ipsocode\Auditing\Models\Audit;
use Ipsocode\Auditing\Support\AuditTables;
use Ipsocode\Auditing\Tests\TestCase;
use Workbench\App\Models\Article;
use Workbench\App\Models\AuditLog;
use Workbench\App\Models\AuditWithoutDetails;

/**
 * `auditing.fast_writes` inserts the `audits` row through the query builder
 * instead of the audit model's create(): the same row and the same returned
 * audit, without the model's own write pipeline.
 */
class FastWritesTest extends TestCase
{
    /**
     * The Eloquent events a create() fires on the audit model, in order.
     */
    private const array MODEL_EVENTS = ['saving', 'creating', 'created', 'saved'];

    public function testFastWritesAreOffByDefault(): void
    {
        $this->assertFalse(Config::boolean('auditing.fast_writes'));
    }

    public function testByDefaultTheAuditIsCreatedThroughTheModel(): void
    {
        $fired = $this->recordAuditModelEvents();

        $this->article();

        $this->assertSame(self::MODEL_EVENTS, $fired->all());
    }

    public function testAFastWriteFiresNoAuditModelEvents(): void
    {
        Config::set('auditing.fast_writes', true);
        $fired = $this->recordAuditModelEvents();

        $article = $this->article(['title' => 'V1']);

        $this->assertSame([], $fired->all());

        $audit = $article->audits()->sole();

        $this->assertSame('created', $audit->event);
        $this->assertSame('V1', $audit->new_values['title']);
    }

    public function testAFastWriteStoresTheRowCreateStores(): void
    {
        $this->freezeTime();

        $created = $this->article(['title' => 'V1']);
        $created->update(['title' => 'V2']);

        Config::set('auditing.fast_writes', true);

        $inserted = $this->article(['title' => 'V1']);
        $inserted->update(['title' => 'V2']);

        $this->assertSame($this->storedUpdate($created), $this->storedUpdate($inserted));
    }

    public function testAFastWriteReturnsTheStoredAudit(): void
    {
        Config::set('auditing.fast_writes', true);
        Config::set('auditing.implementation', AuditLog::class);

        $article = $this->article(['title' => 'V1']);
        $article->title = 'V2';
        $article->setAuditEvent('updated');

        $audit = (new AuditDetails)->audit($article);

        $this->assertInstanceOf(AuditLog::class, $audit);
        $this->assertTrue($audit->exists);
        $this->assertTrue($audit->wasRecentlyCreated);
        $this->assertFalse($audit->isDirty());
        $this->assertSame(['title' => 'V1'], $audit->old_values);
        $this->assertSame(['title' => 'V2'], $audit->new_values);

        $stored = $article->audits()->where('event', 'updated')->sole();

        $this->assertSame($stored->getKey(), $audit->getKey());
        // The same attributes, whatever order the table returns its columns in.
        $this->assertSame($this->sorted($stored->getAttributes()), $this->sorted($audit->getAttributes()));
    }

    public function testAFastWriteKeepsATimestampThePayloadCarries(): void
    {
        Config::set('auditing.fast_writes', true);

        $article = $this->article(['title' => 'V1']);
        $article->title = 'V2';
        $article->setAuditEvent('updated');

        $audit = (new AuditDetails)->auditWithData(
            $article,
            ['created_at' => '2020-01-02 03:04:05.678'] + $article->toAudit()
        );

        $stored = DB::table(AuditTables::audits())->where('id', $audit->getKey())->sole();

        $this->assertSame('2020-01-02 03:04:05.678', $stored->created_at);
        $this->assertNotSame('2020-01-02 03:04:05.678', $stored->updated_at);
        $this->assertNotNull($stored->updated_at);
    }

    public function testAFastWriteStampsNothingWhileTimestampsAreOff(): void
    {
        Config::set('auditing.fast_writes', true);

        $article = Audit::withoutTimestamps(fn (): Article => $this->article());

        $stored = DB::table(AuditTables::audits())->where('auditable_id', $article->getKey())->sole();

        $this->assertNull($stored->created_at);
        $this->assertNull($stored->updated_at);
    }

    public function testAFastWriteWithoutADetailsRelationRollsBack(): void
    {
        Config::set('auditing.fast_writes', true);
        Config::set('auditing.implementation', AuditWithoutDetails::class);

        try {
            Article::factory()->create();
            $this->fail('Expected the driver to refuse an implementation with no details() relation.');
        } catch (AuditingException $exception) {
            $this->assertStringContainsString('must expose a details() relation', $exception->getMessage());
        }

        $this->assertSame(0, AuditWithoutDetails::query()->count());
    }

    /**
     * Record the Eloquent events the audit model fires from here on.
     *
     * @return Collection<int, string>
     */
    private function recordAuditModelEvents(): Collection
    {
        $fired = collect();

        foreach (self::MODEL_EVENTS as $event) {
            Event::listen("eloquent.{$event}: " . Audit::class, function () use ($fired, $event): void {
                $fired->push($event);
            });
        }

        return $fired;
    }

    /**
     * The stored `updated` audit of a model with its detail rows, without the
     * keys that differ from one model to the next.
     *
     * @return array{audit: array<string, mixed>, details: array<int, array<string, mixed>>}
     */
    private function storedUpdate(Article $article): array
    {
        $audit = DB::table(AuditTables::audits())
            ->where('auditable_id', $article->getKey())
            ->where('event', 'updated')
            ->sole();

        return [
            'audit' => array_diff_key((array) $audit, ['id' => true, 'auditable_id' => true]),
            'details' => DB::table(AuditTables::auditDetails())
                ->where('audit_id', $audit->id)
                ->orderBy('field')
                ->get(['field', 'old_value', 'new_value', 'created_at'])
                ->map(fn (object $detail): array => (array) $detail)
                ->all(),
        ];
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function sorted(array $attributes): array
    {
        ksort($attributes);

        return $attributes;
    }
}
