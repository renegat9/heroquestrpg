// Mise en forme des données de RÉFÉRENCE du guide (GET /api/guide) : les effets
// des objets/sorts/pièges et les capacités des monstres sont des specs
// mécaniques JSON (clés destinées au moteur). On les traduit ici en libellés
// français lisibles pour la page /guide. Toute clé inconnue retombe sur un
// rendu « clé: valeur » humanisé — jamais de trou ni de JSON brut à l'écran.

/** Bonus chiffrés → « +N libellé » (valeur positive préfixée d'un +). */
const EFFETS_BONUS = {
    bonus_pv_body_max: 'PV Body maximum',
    bonus_pv_mind_max: 'PV Mind maximum',
    des_attaque: "dé(s) d'attaque",
    des_defense: 'dé(s) de défense',
    bonus_des_attaque: "dé(s) d'attaque",
    bonus_des_defense: 'dé(s) de défense',
    des_degats: 'dé(s) de dégâts',
    soin_pv_body: 'PV Body soignés',
    soin_pv_mind: 'PV Mind soignés',
};

/** Valeurs chiffrées « nombre puis libellé » (ex. « 1 dégât de Body »). */
const EFFETS_QTE = {
    degats_pv_body: 'dégât(s) de Body',
    // Dague de jet magique : « always inflicts one Body Point of damage ».
    // ⚠ Le libellé ne dit plus « garanti » : depuis le 2026-09-02 les deux sorts
    // de feu portent la même clé et leur montant, lui, se réduit — la cible
    // lance des dés rouges. C'est `des_resistance` qui le dit juste à côté.
    des_attaque_zone: 'dé(s) d\'attaque sur la zone, défendus normalement',
    degats_fixes: 'dégât(s) fixe(s), sans dés d\'attaque',
    // Arc elfique de Vindication (arbitrage de René, 2026-09-16) : dégâts par flèche.
    degats_sauf_bouclier_noir: 'dégât(s) par flèche, sauf bouclier noir de la cible',
    des_resistance: 'dé(s) rouge(s) de résistance (chaque 5 ou 6 annule 1 dégât)',
    // Pièges de sol (livret de Zargon p. 14, 2026-09-25) : le guide affichait
    // la clé brute « des combat: 3 ».
    des_combat: 'dé(s) de combat, sans défense (1 PV par crâne)',
};

/** Soins exprimés en DÉS (`soin_pv_body_de: 6` = 1d6) — la Fiole de soin du
 *  deck de fouille, à ne pas confondre avec la Potion de soin du marché qui
 *  rend un montant fixe (`soin_pv_body`). Le guide affichait « soin pv body
 *  de : 6 », ce qui se lisait comme 6 PV fixes : l'inverse de la règle. */
const EFFETS_DE = {
    soin_pv_body_de: 'PV Body soignés',
    soin_pv_mind_de: 'PV Mind soignés',
};

/** Valeurs chiffrées « libellé puis nombre » (ex. « difficulté 3 »). */
const EFFETS_VALEUR = {
    charges: 'Utilisations',
    difficulte: 'Difficulté',
    difficulte_non_lanceur: 'Difficulté (hors lanceur)',
    cout: 'Coût',
    deplacement_multiplie: 'Déplacement ×',
};

/** Clés booléennes → libellé affiché quand la valeur est vraie. */
const EFFETS_BOOL = {
    attaque_supplementaire: 'Attaque supplémentaire ce tour',
    // Armure de plates (carte officielle 2021, René 2026-09-24) : « 1 seul dé
    // rouge de mouvement » — chez nous (base + UN SEUL d6), le porteur perd
    // LE dé. Remplace un ancien chiffre (`malus_deplacement`) qui affichait
    // « Déplacement −2 », non sourcé (conversion fan Sjeng).
    deplacement_sans_d6: 'Le dé de déplacement ne compte pas : avance de sa base seule',
    deux_mains: 'Arme à deux mains',
    restaure_sorts: 'Rend tous les sorts épuisés',
    second_sort_par_tour: 'Un second sort par tour',
    sort_non_epuise: 'Le prochain sort ne s’épuise pas',
    incompatible_deux_mains: 'Incompatible deux mains',
    attaque_diagonale: 'Attaque en diagonale',
    // Tempête de Glace (2026-11-13) : « Cannot be used in corridors » — ni offert, ni lu dans un couloir.
    hors_couloir: 'Interdit en couloir',
    inutilisable_adjacent: 'Inutilisable au contact',
    jetable: 'Jetable',
    defense_applicable: 'Défense applicable',
    saute_tour: 'La cible passe son prochain tour',
    ouvre_porte: 'Ou : ouvre une porte à distance',
    franchit_mur: 'Franchit les murs',
    bloc_permanent: 'La case devient un bloc de pierre permanent (bloque le passage et la vue)',
    // Hache balancière (F5815 p. 6, lot E2) : elle frappe chaque héros qui entre, jusqu'à ce qu'on la désamorce.
    reste_arme: 'Reste armé après chaque déclenchement, jusqu\'au désamorçage',
    marche_continue: 'Blesse sans arrêter la marche ni finir le tour',
    franchissable: 'Franchissable',
    // Pont de Glace (lot 4, 2026-11-13) : un parchemin peut couvrir ce piège de sol, qui ne se déclenche plus sous la glace.
    pontable: 'Peut être couvert par un Pont de Glace',
    permet_desamorcage: 'Permet le désamorçage',
    aleatoire: 'Aléatoire',
    automatique: 'Automatique',
    // Sorts (Morcar et antérieurs) dont la clé tombait sur le repli « clé : oui ».
    exclut_soi: 'Ne vise pas le lanceur',
    ignore_pieges_fosse: 'Ignore les fosses',
    image_miroir: 'Une image du héros attire la première attaque',
    pioche_sans_peril: 'Pioche sans risquer de carte de piège',
    pioche_triple: 'Tire 3 cartes de trésor au lieu d\'une et garde celles que l\'on veut',
    oublie_sort: 'Un lanceur adverse perd un sort au hasard pour la quête',
    pose_ombre: 'Pose un voile d\'ombre (3 cases sur 2) : on n\'y attaque pas, on n\'y voit pas à travers',
    rayon: 'Rayon : traverse les figures jusqu\'à un mur ou une porte close',
    relance_jet: 'Relance tous les dés d\'une attaque, d\'une défense ou d\'un déplacement (réaction, sans action)',
    restaure_pv_mind: 'Rend tout le Mind',
    tour_supplementaire: 'Un tour supplémentaire',
    vision_salle: 'Révèle le contenu d\'une salle, où qu\'elle soit',
    teleportation: 'Téléporte le héros ailleurs dans le donjon',
    degats_selon_armure: 'Dégâts selon l\'armure portée',
    // Piège de lianes (Jungles of Delthrak) : le bouclier blanc esquive, le tour continue.
    esquive_sur_bouclier: 'Un bouclier blanc l\'esquive : le héros continue',
};

/**
 * Vocabulaires de mots-clés (App\Engine\DureeEffet, App\Engine\MotsClesSort) →
 * français lisible. Sans ces tables, le repli générique affichait la valeur
 * brute : « Durée : premier degat subi », « Résistance : jet mind » — lisible
 * de justesse, et sans accents.
 */
const VALEURS = {
    duree: {
        prochaine_attaque: "jusqu'à la prochaine attaque",
        prochaine_defense: "jusqu'à la prochaine défense",
        premier_degat_subi: "jusqu'au premier dégât subi",
        ce_tour: 'ce tour',
        prochain_tour: "jusqu'au prochain tour",
        fin_du_combat: "jusqu'à la fin du combat",
        prochain_deplacement: "jusqu'au prochain déplacement",
        plus_de_monstre_en_vue: "jusqu'à ce qu'aucun monstre ne soit plus en vue",
    },
    regain: {
        body_au_max: 'quand le Body revient à son maximum',
        monstre_vaincu: 'quand le lanceur vainc un monstre',
        allie_deux_boucliers_blancs: 'quand un autre héros en vue pare avec 2 boucliers blancs',
    },
    condition_monstre: {
        terrifie: 'terrifié',
        ralenti: 'ralenti',
        paralyse: 'paralysé',
        enchaine: "enchaîné : ni déplacement ni attaque, mais il peut défendre et lancer des sorts",
    },
    condition_bonus_attaque: { au_contact: 'seulement au contact' },
    zone: {
        heros_en_vue: 'tous les héros en vue',
        salle_du_lanceur: 'la salle du lanceur',
        // Zones de HÉROS au catalogue (2026-11-13) : la Morsure du Froid, et la Tempête de Glace — un carré que le joueur choisit.
        contact: 'les monstres à son contact, jamais en diagonale',
        carre_2x2: 'un carré de 2 × 2 cases que le joueur choisit, dans la salle, alliés compris',
    },
    declencheur: {
        ouverture_tresor: "à l'ouverture d'un trésor",
        hurricane: "au passage d'un héros : l'ouragan le repousse",
        fireburst_differe: "au passage d'un héros : explose au tour du MJ",
        // Lot E4 : un piège de porte part à l'OUVERTURE à la main de sa porte, jamais à la marche.
        ouverture_porte: "à l'ouverture de la porte à la main, si le piège n'est pas désamorcé",
    },
    detection: { fouille_du_tresor: 'à la fouille du trésor' },
    desarmage_special: { lame_balanciere: 'lame balancière : se neutralise par un geste précis' },

    resistance: {
        jet_mind: 'jet de Mind',
        aucune: 'aucune — l\'effet s\'applique',
        des_rouges: 'dés rouges (chaque 5 ou 6 annule 1 dégât)',
        des_mind: 'dés de Mind de la cible (0 Mind : aucune défense)',
        rupture_6_par_mind: 'rupture : 1 dé par point de Mind, un 6 réveille — sur-le-champ puis à chaque tour',
    },
    cible: {
        soi: 'soi-même',
        heros: 'un héros (soi compris)',
        monstre: 'un monstre',
        monstres_zone: 'des monstres (zone)',
        figures_zone: 'des monstres et des héros (zone, lanceur compris)',
        lanceur_dread: 'un lanceur de sorts adverse',
    },
    portee: { distance: 'à distance', corps_a_corps: 'au contact' },
};

/** Clés à valeur textuelle/énumérée → « libellé : valeur ». */
const EFFETS_ENUM = {
    portee: 'Portée',
    type_degat: 'Nature du dégât',
    immunite_degat: 'Immunise contre',
    cible: 'Cible',
    condition_appliquee: 'Applique',
    retire_condition: 'Retire',
    duree: 'Durée',
    fin: 'Prend fin',
    resistance: 'Résistance',
    declencheur: 'Déclencheur',
    detection: 'Détection',
    jet: 'Jet',
    frequence: 'Fréquence',
    si: 'Si',
    condition: 'Condition',
    contexte: 'Contexte',
    regain: 'Redevient lançable',
    condition_monstre: 'Condition infligée',
    condition_bonus_attaque: 'Bonus d\'attaque',
    zone: 'Zone',
    pose_mur_magique: 'Pose (2 cases, 1 PV, 6 dés de défense)',
    // Pont de Glace (lot 4, 2026-11-13) : une tuile de glace magique couvre un piège ou une plaque, permanente jusqu'à la fin de la quête.
    pose_pont: 'Pose (un pont de glace sur un piège ou une plaque)',
    desarmage_special: 'Désarmement',
    reaction: 'Réaction',
    portee_recul: 'Repousse jusqu\'à (cases)',
    cout: 'Coût', // capté ici quand le coût est textuel (ex. « déplacement du tour »)
};

/* Les capacités des monstres ne se traduisent plus ici (2026-11-06) : le serveur publie leurs phrases
   (`monstres[].capacites_libelles`, `App\Partie\LibellesCapacitesMonstre`), la même liste que la fiche de la table
   et le livret. Une copie locale aurait dérivé de la règle qu'elle décrit. */

/** Humanise une valeur brute (snake_case → « snake case »). */
function humaniser(v) {
    if (v === true) return 'oui';
    if (v === false) return 'non';
    if (typeof v === 'string') return v.replace(/_/g, ' ');
    return String(v);
}

/**
 * Un objet d'effet JSON → liste de chips lisibles [{ texte }].
 * Ignore les clés purement internes (références d'id).
 */
export function effetVersChips(effet) {
    if (!effet || typeof effet !== 'object') return [];
    // `sort_nom` double le nom de la pièce (un parchemin porte le nom de son
    // sort) ; `sort_id` est une référence interne. Ni l'un ni l'autre n'apprend
    // quoi que ce soit au joueur.
    // Mots dont la MÉCANIQUE N'EXISTE PAS (App\Engine\MotsClesSort::NON_IMPLEMENTES).
    // Le guide annonçait « Invocation éphémère » sur Génie alors qu'aucun
    // mécanisme d'invocation n'est implémenté : promettre au joueur une règle
    // que le moteur n'applique pas est pire que se taire. À réafficher le jour
    // où la mécanique existe.
    const NON_IMPLEMENTES = new Set(['invocation_ephemere']);
    // Clauses conditionnelles des artefacts : rendues À PART juste en dessous,
    // pas ignorées — le repli générique en aurait fait du JSON brut.
    const RENDUES_A_PART = new Set(['des_attaque_contre', 'attaque_double_contre']);
    const RENDUES_A_PART_2 = new Set(['zone_lames', 'reaction']);
    // Pièges du plan des restes (2026-10-29) : des valeurs STRUCTURÉES que le repli générique rendait « [object Object] »
    // (vu à l'écran dans le guide le 2026-10-30), et deux clés qu'il rendait en mot brut (« mare : oui »).
    // Lot E4 : `sort_cibles` (le Sommeil d'un coffre) et `chausse_trappes` (la chausse-trappe cachée) sont rendues plus bas.
    const RENDUES_A_PART_3 = new Set(['saut_long', 'dans_la_fosse', 'mare', 'sort_dread', 'sort_cibles', 'chausse_trappes']);
    const IGNORE = new Set(['sort_id', 'sort_nom', ...NON_IMPLEMENTES, ...RENDUES_A_PART, ...RENDUES_A_PART_2, ...RENDUES_A_PART_3]);
    const chips = [];

    // Clauses CONDITIONNELLES des artefacts : « 4 dés contre Squelette,
    // Zombie, Momie », « frappe deux fois : Orque ». Le repli générique
    // rendait l'objet JSON brut à l'écran.
    if (Array.isArray(effet.des_attaque_contre?.noms)) {
        chips.push({ texte: `${effet.des_attaque_contre.des} dé(s) contre ${effet.des_attaque_contre.noms.join(', ')}` });
    }
    if (Array.isArray(effet.attaque_double_contre)) {
        chips.push({ texte: `Frappe deux fois : ${effet.attaque_double_contre.join(', ')}` });
    }
    // Lame balançoire : la zone est une ligne de cases. Ailes sombres : la
    // réaction est un objet `{sur, action}` que le repli rendait en JSON brut.
    if (Array.isArray(effet.zone_lames)) {
        chips.push({ texte: `Frappe ${effet.zone_lames.length} cases en ligne` });
    }
    if (effet.reaction && effet.reaction.action === 'annule_degats') {
        chips.push({ texte: 'Réaction : annule les dégâts subis (sans dépenser d\'action)' });
    }
    // FOSSE LONGUE : le saut « par le bout » et l'état du héros tombé au fond.
    if (effet.saut_long && typeof effet.saut_long === 'object') {
        const face = { bouclier_noir: 'un bouclier noir', bouclier_blanc: 'un bouclier blanc', crane: 'un crâne' }[effet.saut_long.face] ?? humaniser(effet.saut_long.face);
        chips.push({ texte: `Saut par le bout : un dé de combat, réussi sur ${face}` });
    }
    if (effet.dans_la_fosse && typeof effet.dans_la_fosse === 'object') {
        const malus = effet.dans_la_fosse.malus_des_combat ?? 1;
        const sortie = (effet.dans_la_fosse.sortie_sur ?? []).join(' ou ');
        chips.push({ texte: `Au fond : ${malus} dé de combat de moins en attaque et en défense${sortie ? ` ; on en sort sur ${sortie} au dé rouge` : ''}` });
    }
    // MARE (d'acide) : elle reste au sol, armée — ce n'est pas une fosse qu'on referme.
    if (effet.mare === true) {
        chips.push({ texte: 'Reste au sol, armée, après chaque passage' });
    }
    // Un piège qui LANCE un sort de Dread (coffre piégé de Spirit Queen's Torment).
    // Lot E4 : un sort de CONTRÔLE (Sommeil) touche jusqu'à `sort_cibles` héros de la salle, et non le seul fouilleur.
    if (typeof effet.sort_dread === 'string') {
        chips.push({ texte: effet.sort_cibles
            ? `Lance le sort de Dread « ${effet.sort_dread} » sur jusqu'à ${effet.sort_cibles} héros de la salle`
            : `Lance le sort de Dread « ${effet.sort_dread} » sur le fouilleur, qui y résiste de ses dés rouges` });
    }
    // Lot E4 : une chausse-trappe CACHÉE — un jet, un bouclier blanc laisse passer, toute autre face arrête le pas, sans dégât.
    if (effet.chausse_trappes === true) {
        chips.push({ texte: 'Chausse-trappe cachée : un dé de combat, un bouclier blanc laisse passer, toute autre face arrête le pas (sans dégât)' });
    }
    // Un piège de lianes ESQUIVÉ par un bouclier blanc : son « sans défense » serait faux.
    const esquivable = effet.esquive_sur_bouclier === true;
    for (const [k, v] of Object.entries(effet)) {
        if (IGNORE.has(k) || v == null) continue;
        // `duree: 0` n'est pas une durée : c'est l'absence de durée. Le guide
        // affichait « Durée : 0 » sur les potions de force et de défense, ce
        // qui se lit comme « expire immédiatement ». La clé est désormais
        // CÂBLÉE (App\Engine\DureeEffet, doc 19 §2) : les potions portent un
        // mot-clé — `prochaine_attaque`, `fin_du_combat` — que le guide traduit
        // via VALEURS.duree. Le filtre ne reste que pour les catalogues d'avant.
        if (k === 'duree' && (v === 0 || v === '0')) continue;
        if (k === 'des_combat' && esquivable && typeof v === 'number') {
            chips.push({ texte: `${v} dé(s) de combat (1 PV par crâne)` });
        } else if (k === 'retient' && typeof v === 'string') {
            // Piège de lianes : la sortie est l'action « Détruire les entraves » (MenuMoteur).
            chips.push({ texte: `Retient le héros : ${v} — une action « Détruire les entraves » le libère` });
        } else if (k in EFFETS_DE && typeof v === 'number') {
            chips.push({ texte: `1d${v} ${EFFETS_DE[k]}` });
        } else if (k in EFFETS_BONUS && typeof v === 'number') {
            chips.push({ texte: `${v > 0 ? '+' : ''}${v} ${EFFETS_BONUS[k]}` });
        } else if (k in EFFETS_QTE && typeof v === 'number') {
            chips.push({ texte: `${v} ${EFFETS_QTE[k]}` });
        } else if (k in EFFETS_VALEUR && typeof v === 'number') {
            const label = EFFETS_VALEUR[k];
            chips.push({ texte: label.endsWith('×') ? `${label}${v}` : `${label} ${v}` });
        } else if (k in EFFETS_BOOL) {
            if (v) chips.push({ texte: EFFETS_BOOL[k] });
        } else if (k in EFFETS_ENUM) {
            const traduire = (x) => VALEURS[k]?.[x] ?? humaniser(x);
            const texte = Array.isArray(v) ? v.map(traduire).join(' ou ') : (typeof v === 'object' ? humaniser(JSON.stringify(v)) : traduire(v));
            chips.push({ texte: `${EFFETS_ENUM[k]} : ${texte}` });
        } else {
            chips.push({ texte: `${humaniser(k)} : ${humaniser(v)}` });
        }
    }
    return chips;
}


/** Libellés d'affichage des énumérations de catalogue. */
export const CATEGORIE_OBJET = {
    arme: 'Armes', armure: 'Armures', outil: 'Outils', consommable: 'Consommables', parchemin: 'Parchemins',
};
export const RARETE = {
    commun: 'Commun', peu_commun: 'Peu commun', rare: 'Rare', unique: 'Unique',
};
export const EMPLACEMENT = {
    arme_principale: 'Main principale', arme_secondaire: 'Main secondaire', casque: 'Casque', armure: 'Armure', talisman: 'Talisman', sac: 'Sac', consommable: 'Consommable',
};
export const TIER_MONSTRE = { base: 'Sbires', sous_boss: 'Sous-boss', boss: 'Boss' };
/* Les 4 écoles élémentaires ET les RÉPERTOIRES DE CLASSE (2026-08-12).
   ⚠ Sans ces quatre dernières entrées, le guide jetait 15 sorts en silence :
   son groupement filtrait sur les seuls éléments, et les sorts du Barde, du
   Druide, du Warlock et de l'Elfe n'apparaissaient NULLE PART. */
export const ELEMENT = {
    feu: { l: 'Feu', ic: 'local_fire_department' },
    eau: { l: 'Eau', ic: 'water_drop' },
    terre: { l: 'Terre', ic: 'landslide' },
    air: { l: 'Air', ic: 'air' },
    barde: { l: 'Répertoire du Barde', ic: 'music_note' },
    druide: { l: 'Répertoire du Druide', ic: 'forest' },
    warlock: { l: 'Répertoire du Warlock', ic: 'local_fire_department' },
    elfique: { l: 'Répertoire elfique', ic: 'nature' },
    // Répertoires OPTIONNELS (Wizards of Morcar, 2026-10-06) : les CINQ
    // classes de lanceurs peuvent les choisir à la place d'un répertoire
    // connu (`PUT /groupes/{id}/sorts-repertoire`) — même piège déjà payé
    // juste au-dessus : sans ces trois entrées, le guide jetterait les 5
    // sorts portés en silence.
    protection: { l: 'Spells of Protection', ic: 'shield' },
    detection: { l: 'Spells of Detection', ic: 'visibility' },
    tenebres: { l: 'Spells of Darkness', ic: 'dark_mode' },
};

/* Ordre d'affichage des groupes de sorts : les écoles d'abord (elles sont le
   socle), puis les répertoires réservés à une classe, puis les répertoires
   OPTIONNELS (ouverts à tous, 2026-10-06). */
export const ORDRE_ELEMENTS = ['feu', 'eau', 'terre', 'air', 'elfique', 'barde', 'druide', 'warlock',
    'protection', 'detection', 'tenebres'];
/* RACE d'une classe (`classes_heros.race`) : elle porte le SOCLE de mouvement
   — nain 3 · halfling 3 · humain 4 · elfe 5 — et n'existait qu'en commentaire
   avant le 2026-08-13. */
export const RACE = {
    humain: { l: 'Humain', ic: 'person' },
    nain: { l: 'Nain', ic: 'hardware' },
    elfe: { l: 'Elfe', ic: 'nature' },
    halfling: { l: 'Halfling', ic: 'child_care' },
};

export const TYPE_SORT = { degats: 'Dégâts', mental: 'Mental', utilitaire: 'Utilitaire' };
export const TYPE_TALENT = { passif: 'Passif', actif: 'Actif', deblocage: 'Déblocage' };
export const CLASSE = {
    barbare: { l: 'Barbare', ic: 'sports_martial_arts' },
    nain: { l: 'Nain', ic: 'hardware' },
    elfe: { l: 'Elfe', ic: 'nature' },
    magicien: { l: 'Magicien', ic: 'auto_awesome' },
    barde: { l: 'Barde', ic: 'music_note' },
    druide: { l: 'Druide', ic: 'forest' },
    warlock: { l: 'Warlock', ic: 'local_fire_department' },
    rogue: { l: 'Rogue', ic: 'swords' },
    moine: { l: 'Moine', ic: 'self_improvement' },
    chevalier: { l: 'Chevalier', ic: 'shield' },
    berserker: { l: 'Berserker', ic: 'whatshot' },
    explorateur: { l: 'Explorateur', ic: 'explore' },
};
export const DESARMABLE = { oui: 'Désamorçable', non: 'Non désamorçable', partiel: 'Désamorçage partiel' };

/** Maîtrises d'équipement (doc 01 §7) : `objets.tag_equipement` exige,
 *  `classes_heros.tags_equipement` accorde, un talent `deblocage` ajoute. */
export const TAG_EQUIPEMENT = {
    arme_legere: 'Armes légères',
    arme_courante: 'Armes courantes',
    arme_distance: 'Armes de jet et de tir',
    arme_deux_mains: 'Armes à deux mains',
    arme_arc_long: 'Arcs longs',
    arme_arc_court: 'Arcs courts',
    arme_erudit: 'Armes d\u2019érudit',
    armure_legere: 'Armures légères',
    armure_lourde: 'Armures lourdes',
    armure_magicien: 'Protections arcaniques',
    bouclier: 'Boucliers',
    // Restrictions de CLASSE : le tag ne dit pas une famille d'objets mais
    // « réservé à ». Ils s'affichaient en brut (`talisman_barbare`) sur la
    // fiche de classe du guide, seul endroit où un joueur les rencontre.
    arme_warlock: 'Baguette de warlock',
    outil_rogue: 'Outils de rogue',
    potion_barbare: 'Potions du barbare',
    potion_elfe: 'Potions de l\u2019elfe',
    talisman_barbare: 'Talisman du barbare',
    talisman_barde: 'Talisman du barde',
    talisman_berserker: 'Talisman du berserker',
    talisman_chevalier: 'Talisman du chevalier',
    talisman_druide: 'Talisman du druide',
    talisman_elfe: 'Talisman de l\u2019elfe',
    talisman_explorateur: 'Talisman de l\u2019explorateur',
    talisman_magicien: 'Talisman du magicien',
    talisman_moine: 'Talisman du moine',
    talisman_nain: 'Talisman du nain',
    talisman_rogue: 'Talisman du rogue',
    talisman_warlock: 'Talisman du warlock',
};

/**
 * Qui peut porter quoi.
 *
 * Croise les trois sources de la règle : les tags de base de chaque classe, les
 * tags qu'un nœud `deblocage` de son arbre ajoute
 * (`effet.mecanique === 'acces_equipement'`), et le tag exigé par la pièce.
 *
 * ⚠ Une classe SANS tags déclarés n'a AUCUNE restriction (le moteur échoue
 * ouvert : une donnée de référence manquante ne doit jamais enfermer un héros
 * hors de son propre équipement de départ). On la rend donc « autorisée », sans
 * quoi le guide annoncerait une interdiction que le jeu n'applique pas.
 *
 * @param {Array} classes      guide.classes
 * @param {Array} competences  guide.competences
 * @returns {(tag: string|null) => {base: string[], debloque: Array<{classe: string, talent: string}>}}
 */
export function accesEquipement(classes, competences) {
    const deblocages = [];
    for (const c of competences ?? []) {
        const e = c.effet;
        if (!e || e.mecanique !== 'acces_equipement' || !Array.isArray(e.tags)) continue;
        for (const tag of e.tags) deblocages.push({ tag, classe: c.classe, talent: c.nom });
    }

    return (tag) => {
        if (!tag) return { base: [], debloque: [], libre: true }; // pièce sans maîtrise exigée
        const base = [];
        for (const c of classes ?? []) {
            const tags = Array.isArray(c.tags_equipement) ? c.tags_equipement : [];
            if (tags.length === 0 || tags.includes(tag)) base.push(c.nom);
        }
        const debloque = deblocages
            .filter((d) => d.tag === tag && !base.includes(d.classe))
            .map(({ classe, talent }) => ({ classe, talent }));

        return { base, debloque, libre: false };
    };
}
