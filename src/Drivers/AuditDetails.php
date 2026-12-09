<?php

declare(strict_types=1);

namespace Ipsocode\Auditing\Drivers;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Facades\Config;
use Ipsocode\Auditing\Contracts\AcceptsResolvedAudit;
use Ipsocode\Auditing\Contracts\Audit;
use Ipsocode\Auditing\Contracts\Auditable;
use Ipsocode\Auditing\Contracts\AuditDriver;
use Ipsocode\Auditing\Exceptions\AuditingException;
use Ipsocode\Auditing\Support\AuditColumns;
use Ipsocode\Auditing\Support\AuditPayload;
use Ipsocode\Auditing\Support\AuditTables;
use Ipsocode\Auditing\Support\NormalizesAuditValues;

class AuditDetails implements AuditDriver, AcceptsResolvedAudit
{
    use NormalizesAuditValues;

    /**
     * Writes one `audits` row and one `audit_details` row per audited field.
     */
    public function audit(Auditable $model): ?Audit
    {
        return $this->auditWithData($model, $model->toAudit());
    }

    public function auditWithData(Auditable $model, array $data): ?Audit
    {
        $oldValues = $data['old_values'] ?? [];
        $newValues = $data['new_values'] ?? [];

        unset($data['old_values'], $data['new_values']);

        /** @var class-string<Audit&Model> $auditClass */
        $auditClass = Config::string('auditing.implementation');

        if (! method_exists($auditClass, 'details')) {
            throw new AuditingException(sprintf(
                'The audit implementation %s must expose a details() relation to use the audit_details driver',
                $auditClass
            ));
        }

        // Both writes run on the Audit model's own connection (`auditing.connection`;
        // AuditDetail::getConnectionName() reads nothing else): a transaction on the
        // default connection would not roll back a half-written audit.
        return (new $auditClass)->getConnection()->transaction(function () use ($auditClass, $data, $oldValues, $newValues) {
            /** @var Audit $audit */
            $audit = call_user_func([$auditClass, 'create'], $data);

            $fields = AuditPayload::fields($oldValues, $newValues);

            if ($fields !== []) {
                $details = $audit->details();

                // insert() bypasses the relation's own event/casting pipeline, so
                // the foreign key and the timestamp it would normally stamp on
                // create() have to be set explicitly here.
                $createdAt = $details->getRelated()->freshTimestampString();

                $details->insert(array_map(fn ($field) => [
                    'audit_id' => $audit->getKey(),
                    'field' => $field,
                    'old_value' => $this->normalizeValue($oldValues[$field] ?? null),
                    'new_value' => $this->normalizeValue($newValues[$field] ?? null),
                    'created_at' => $createdAt,
                ], $fields));
            }

            return $audit;
        });
    }

    public function prune(Auditable $model): bool
    {
        if (($threshold = $model->getAuditThreshold()) > 0) {
            $relation = $model->audits();
            $auditClass = get_class($relation->getModel());
            $auditModel = new $auditClass;
            $keyName = AuditColumns::key($auditModel);

            // Cloned before the delete query below joins onto it — the relation's
            // query builder is mutated in place by leftJoinSub(), so the subquery
            // has to be captured first or it would inherit that join too.
            $subQuery = (clone $relation->getQuery())
                ->select($keyName)
                // Two audits can still share a millisecond, so the
                // auto-incrementing key breaks the tie in insertion order.
                ->latest()
                ->orderByDesc($keyName)
                ->limit($threshold);

            $excess = $relation
                ->leftJoinSub(
                    $subQuery,
                    'audit_threshold',
                    function ($join) use ($auditModel, $keyName) {
                        $join->on(
                            $auditModel->getTable() . '.' . $keyName,
                            '=',
                            'audit_threshold.' . $keyName
                        );
                    }
                )
                ->whereNull('audit_threshold.' . $keyName);

            // Details first, and explicitly: the bundled migration cascades, but
            // tables adopted by `auditing:install` may lack ON DELETE CASCADE.
            // A subquery keeps the statement free of one bound key per pruned row.
            return $auditModel->getConnection()->transaction(function () use ($auditModel, $excess, $keyName) {
                $auditModel->getConnection()
                    ->table(AuditTables::auditDetails())
                    ->whereIn(
                        'audit_id',
                        (clone $excess->getQuery())->select($auditModel->getTable() . '.' . $keyName)
                    )
                    ->delete();

                return $excess->delete() > 0;
            });
        }

        return false;
    }
}
