<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use ArnaudMoncondhuy\Synapse\Note;
use ArnaudMoncondhuy\Synapse\NoteStore;
use ArnaudMoncondhuy\Synapse\Thread;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * La mémoire d'un agent : des notes qu'il écrit lui-même et retrouve d'un fil à l'autre.
 *
 * Le sommaire des notes est donné à l'agent avec chaque demande ; il ouvre une note pour en
 * lire le texte. Un carnet reste court : au-delà d'un nombre de notes, l'agent doit regrouper.
 */
final readonly class Memory
{
    public const string WRITE = 'write_note';

    public const string READ = 'read_note';

    private const int MAX_NOTES = 40;

    private const int MAX_SUMMARY = 160;

    private const int MAX_TEXT = 4000;

    /**
     * @param string $notebook le nom du carnet : des agents qui le partagent partagent leurs notes
     */
    public function __construct(
        private NoteStore $notes,
        private MemoryScope $scope,
        private string $notebook,
    ) {
    }

    /**
     * Le carnet des notes d'un fil. Rien, quand le fil n'a pas le repère que la portée réclame.
     */
    public function notebookOf(Thread $thread): ?string
    {
        return match ($this->scope) {
            MemoryScope::Agent => $this->notebook,
            MemoryScope::Owner => null === $thread->owner ? null : $this->notebook.'/owner/'.$thread->owner,
            MemoryScope::Subject => null === $thread->subject ? null : $this->notebook.'/subject/'.$thread->subject,
        };
    }

    /**
     * Le sommaire d'un carnet : le nom et la ligne de présentation de chaque note.
     *
     * @return list<array{name: string, summary: string}>
     */
    public function index(string $notebook): array
    {
        return array_map(static fn (Note $note): array => ['name' => $note->name, 'summary' => $note->summary], $this->notes->notes($notebook));
    }

    /**
     * Les outils qui écrivent et lisent les notes.
     *
     * @return list<Tool>
     */
    public function tools(): array
    {
        return [
            new Tool(
                new ExecutionReference(self::class, 'write'),
                self::WRITE,
                'Écrit une note que tu retrouveras dans tes prochains échanges, ou remplace celle qui porte déjà ce nom. Note ce qui restera vrai et utile : une préférence, une décision, un piège. Pas le détail de la demande en cours. Un texte vide efface la note.',
                [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Le nom de la note : quelques mots en minuscules, sans accent, séparés par des tirets.'],
                        'summary' => ['type' => 'string', 'description' => 'Une ligne qui dit de quoi parle la note : c\'est elle que tu reliras au début de chaque demande.'],
                        'text' => ['type' => 'string', 'description' => 'Le texte de la note.'],
                    ],
                    'required' => ['name', 'summary', 'text'],
                    'additionalProperties' => false,
                ],
                effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false),
            ),
            new Tool(
                new ExecutionReference(self::class, 'read'),
                self::READ,
                'Rend le texte d\'une de tes notes, d\'après son nom lu dans le sommaire.',
                [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string', 'description' => 'Le nom de la note.']],
                    'required' => ['name'],
                    'additionalProperties' => false,
                ],
                effectHints: new ToolEffectHints(readOnlyHint: true, openWorldHint: false),
            ),
        ];
    }

    /**
     * Ce que la consigne dit des notes.
     */
    public function note(): string
    {
        return "\n\nTu tiens des notes d'un échange à l'autre. Leur sommaire t'est rappelé avec chaque demande : ouvre une note avec l'outil ".self::READ
            .' quand son sujet revient. Quand tu apprends quelque chose qui restera vrai et servira plus tard, note-le avec l\'outil '.self::WRITE
            .', sans attendre qu\'on te le demande et sans le dire.';
    }

    /**
     * @throws \DomainException quand la note ne peut pas être écrite telle quelle
     */
    public function write(string $notebook, string $name, string $summary, string $text, \DateTimeImmutable $now): string
    {
        $name = trim($name);
        $summary = trim(preg_replace('/\s+/', ' ', $summary) ?? '');
        $text = trim($text);

        if (1 !== preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name) || \strlen($name) > 60) {
            throw new \DomainException('Le nom d\'une note s\'écrit en minuscules sans accent, avec des tirets, en soixante caractères au plus');
        }

        if ('' === $text) {
            $this->notes->remove($notebook, $name);

            return \sprintf('La note « %s » est effacée.', $name);
        }

        if ('' === $summary || mb_strlen($summary) > self::MAX_SUMMARY) {
            throw new \DomainException(\sprintf('La ligne de présentation d\'une note tient en %d caractères au plus, et ne peut pas être vide', self::MAX_SUMMARY));
        }

        if (mb_strlen($text) > self::MAX_TEXT) {
            throw new \DomainException(\sprintf('Le texte d\'une note tient en %d caractères au plus : garde l\'essentiel', self::MAX_TEXT));
        }

        if (null === $this->notes->note($notebook, $name) && \count($this->notes->notes($notebook)) >= self::MAX_NOTES) {
            throw new \DomainException(\sprintf('Le carnet compte déjà %d notes : regroupe ou efface des notes avant d\'en ajouter', self::MAX_NOTES));
        }

        $this->notes->write($notebook, new Note($name, $summary, $text, $now));

        return \sprintf('La note « %s » est écrite.', $name);
    }

    /**
     * @throws \DomainException quand le carnet n'a pas de note de ce nom
     */
    public function read(string $notebook, string $name): string
    {
        $note = $this->notes->note($notebook, trim($name));

        if (null === $note) {
            $names = array_map(static fn (Note $known): string => $known->name, $this->notes->notes($notebook));

            throw new \DomainException(\sprintf('Aucune note ne s\'appelle « %s ». Notes du carnet : %s', $name, [] === $names ? 'aucune' : implode(', ', $names)));
        }

        return $note->text;
    }
}
