<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Update;

use Semitexa\Update\Attribute\AsDataPatch;
use Semitexa\Update\Context\DataPatchContext;
use Semitexa\Update\Domain\Contract\DataPatchInterface;
use Semitexa\Update\Domain\Enum\UpdatePhase;

/**
 * Repair the grounding edges the OS wrote against its own owner node.
 *
 * Three writers — the weaver's orphan grounding, the remember skill and the
 * filesystem attach — recorded "owner PART_OF thing". Both halves were wrong:
 * PART_OF asserts containment where only membership of the person's world was
 * known, and its own contract puts the child first, so the owner was recorded
 * as the part. The result read back to the assistant as "you part_of Олена"
 * and "you part_of гітара".
 *
 * This flips those edges to "thing RELATED_TO owner" — the weakest, inferred
 * edge, which is all that was ever known.
 *
 * Scope is deliberately narrow: only edges whose subject is a node flagged
 * is_self. Edges the model actually asserted are never touched, and a genuine
 * containment between two things ("folder part_of project") is left alone.
 *
 * Idempotent: after the flip no such row matches. Skips a row whose flipped
 * form already exists, since (from_id, to_id, relation) is unique.
 */
#[AsDataPatch(
    id: 'repair-weave-self-grounding',
    module: 'semitexa/os',
    phase: UpdatePhase::Post,
    requiresColumns: ['weave_edge' => ['from_id', 'to_id', 'relation'], 'weave_node' => ['properties_json']],
    description: 'Rewrite "owner part_of thing" grounding edges as "thing related_to owner".',
)]
final class RepairWeaveGrounding implements DataPatchInterface
{
    public function apply(DataPatchContext $ctx): void
    {
        // Both statements name one table to write, so SQLite runs them as MySQL does.
        $ownedBySelf = "`relation` = 'part_of' AND `from_id` IN (SELECT `id` FROM `weave_node` WHERE JSON_EXTRACT(`properties_json`, '$.is_self') = TRUE)";

        // Drop any row whose repaired form is already present — the unique
        // triple index would reject the update, and the survivor says the same.
        $ctx->execute(
            <<<SQL
            DELETE FROM `weave_edge`
            WHERE {$ownedBySelf}
              AND EXISTS (
                  SELECT 1 FROM (SELECT * FROM `weave_edge`) x
                  WHERE x.`from_id` = `weave_edge`.`to_id` AND x.`to_id` = `weave_edge`.`from_id` AND x.`relation` = 'related_to'
              )
            SQL,
        );

        // Row by row: the ends are swapped, and MySQL assigns from left to right where SQLite reads the old row.
        foreach ($ctx->query("SELECT `id`, `from_id`, `to_id` FROM `weave_edge` WHERE {$ownedBySelf}")->fetchAll() as $edge) {
            $ctx->execute(
                "UPDATE `weave_edge` SET `from_id` = :thing, `to_id` = :owner, `relation` = 'related_to' WHERE `id` = :id AND `relation` = 'part_of'",
                ['thing' => $edge['to_id'] ?? null, 'owner' => $edge['from_id'] ?? null, 'id' => $edge['id'] ?? null],
            );
        }
    }
}
