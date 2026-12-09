<?php

declare(strict_types=1);

namespace Ipsocode\Auditing\Models;

use Hypervel\Database\Eloquent\Attributes\DateFormat;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Support\Facades\Config;
use Ipsocode\Auditing\Contracts\Audit as AuditContract;
use Ipsocode\Auditing\Support\AuditTables;

/**
 * @property int $id
 * @property int $audit_id
 * @property string $field
 * @property null|string $old_value
 * @property null|string $new_value
 */
// The column holds milliseconds; the grammar default would write whole seconds.
#[DateFormat('Y-m-d H:i:s.v')]
class AuditDetail extends Model
{
    /**
     * Audit details are immutable records — only `created_at` is tracked.
     */
    public const ?string UPDATED_AT = null;

    // @phpstan-ignore hypervel.legacyModelProperty (a subclass's $fillable replaces this list, where an attribute would be merged into it)
    protected array $fillable = [
        'audit_id',
        'field',
        'old_value',
        'new_value',
    ];

    public function getConnectionName(): ?string
    {
        return Config::nullableString('auditing.connection', null);
    }

    public function getTable(): string
    {
        return AuditTables::auditDetails();
    }

    /**
     * @return BelongsTo<AuditContract&Model, $this>
     */
    public function audit(): BelongsTo
    {
        /** @var class-string<AuditContract&Model> $class */
        $class = Config::string('auditing.implementation');

        return $this->belongsTo($class, 'audit_id');
    }
}
