<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un usage qui dit ce que son modèle doit savoir faire : lire un PDF, regarder une image, utiliser
 * les outils.
 *
 * Facultatif : une énumération d'usages qui l'implémente (seul, ou avec `LabelledPurpose`) voit la
 * porte garantir ces besoins. Quand le modèle d'un appel ne sait pas, d'après le catalogue du
 * paquet, la porte prend à sa place le premier modèle de secours qui sait, sinon le premier modèle
 * des réglages qui sait et produit la même chose ; sans aucun, l'appel ne part pas et lève
 * {@see NoAbleModel}. Un modèle que le catalogue ne connaît pas, ou un modèle de texte dont il ne
 * connaît pas les compétences, est cru capable. Un modèle forcé par `CallContext::$model` n'est jamais remplacé :
 * s'il ne sait pas, l'appel lève {@see NoAbleModel}.
 *
 * Ce que l'appel porte vraiment (une image, un PDF, un son, une vidéo, des outils) compte de même,
 * sans que l'usage le déclare.
 */
interface NeedsAbilities extends Purpose
{
    /** Lire les images qu'on lui envoie. */
    public const string IMAGE = 'image';

    /** Lire les PDF qu'on lui envoie. */
    public const string PDF = 'pdf';

    /** Écouter l'audio qu'on lui envoie. */
    public const string AUDIO = 'audio';

    /** Regarder la vidéo qu'on lui envoie. */
    public const string VIDEO = 'video';

    /** Utiliser les outils de l'application. */
    public const string TOOLS = 'tools';

    /** Réfléchir avant de répondre. */
    public const string THINKING = 'thinking';

    /** Répondre dans une forme imposée (un schéma JSON). */
    public const string STRUCTURED = 'structured';

    /**
     * Ce que le modèle de cet usage doit savoir faire, dans les mots du catalogue : `image`, `pdf`,
     * `audio`, `video`, `tools`, `thinking`, `structured`. Une liste vide : aucun besoin.
     *
     * @return list<string>
     */
    public function needs(): array;
}
