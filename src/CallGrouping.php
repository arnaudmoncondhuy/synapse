<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce par quoi le journal regroupe les appels qu'il additionne.
 */
enum CallGrouping: string
{
    /** Par jour, en AAAA-MM-JJ. */
    case Day = 'day';
    /** Par heure, en AAAA-MM-JJ HH:00. */
    case Hour = 'hour';
    case Model = 'model';
    case Purpose = 'purpose';
    /**
     * Par partie de l'application : ce qui précède le premier point de l'usage. Un usage écrit
     * « learning.atelier » appartient à « learning » ; un usage sans point, à lui-même.
     */
    case Module = 'module';
    /** Par compte ; les appels sans compte se rangent sous une clé vide. */
    case Account = 'account';
    /** Par réponse, tous ses appels ensemble ; les appels sans réponse nommée ne comptent pas. */
    case Run = 'run';
    /** Par raison d'échec ; seuls comptent les appels restés sans réponse. */
    case Failure = 'failure';

    public function keyOf(CallRecord $record): ?string
    {
        return match ($this) {
            self::Day => $record->startedAt->format('Y-m-d'),
            self::Hour => $record->startedAt->format('Y-m-d H:00'),
            self::Model => $record->model,
            self::Purpose => $record->purpose,
            self::Module => explode('.', $record->purpose, 2)[0],
            self::Account => $record->account ?? '',
            self::Run => $record->run,
            self::Failure => Outcome::Answered === $record->outcome ? null : ($record->error ?? $record->outcome->value),
        };
    }
}
