<?php

declare(strict_types=1);

namespace App\Partie;

/**
 * Les phrases du fil de combat pour les effets AUTOMATIQUES que le formateur
 * ne savait pas dire (verdict Morcar 2026-10-09 §1) : soins et sorts de soutien,
 * déplacements et réveils des monstres, capacités des boss, libération des
 * captifs, votes, portes…
 *
 * Un TRAIT de {@see JournalCombat}, pas une classe voisine : ces méthodes
 * partagent `info()` et le registre {@see JournalCombat::TYPES}, et une
 * seconde porte d'entrée aurait rouvert la faute qu'elles referment — deux
 * formateurs, dont l'un oublie un type.
 *
 * Règle d'écriture : une phrase LISIBLE qui nomme l'acteur, la cible et
 * l'EFFET (jamais « X lance Y » seul), avec le `ton` que l'icône de la manette
 * sait rendre (`degats`, `mort`, `subit`, `chute`, `pare`, `succes`, `echec`,
 * `tresor`, `info`).
 */
trait LignesEffetsAutomatiques
{
    /**
     * LE MÉTÉORE de Qwindrak (`attaque_monstre` avec `meteore: true`, `MoteurMeteore`) : un coup qui tombe du ciel
     * après l'action d'un héros — dit comme tel, avec ses deux dés, son issue et, si le héros tombe, sa chute.
     * La défense du héros est celle d'une attaque ordinaire (`detailDes()` la montre).
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function meteore(array $a): array
    {
        $monstre = (string) ($a['monstre'] ?? 'Qwindrak');
        $cible = (string) ($a['cible']['nom'] ?? 'un héros');
        $degats = (int) ($a['degats'] ?? 0);
        $des = $this->detailDes($a);

        if ($degats <= 0) {
            return [(int) ($a['touches'] ?? 0) === 0
                ? ['texte' => "Un météore de {$monstre} s'abat sur {$cible} — il le manque{$des}", 'ton' => 'echec']
                : ['texte' => "{$cible} pare le météore de {$monstre}{$des}", 'ton' => 'pare']];
        }

        $lignes = [['texte' => "Un météore de {$monstre} frappe {$cible} (−{$degats} PV){$des}", 'ton' => 'subit']];

        if (! empty($a['cible_tombee'])) {
            $lignes[] = ['texte' => "{$cible} s'effondre !", 'ton' => 'chute'];
        }

        return $lignes;
    }

    /**
     * L'ÉVEIL d'un adversaire qui dormait jusqu'à son déclencheur (`MoteurDormants`) : dit QUI s'éveille et POURQUOI,
     * jamais ce qu'il va faire — la figure s'anime sous les yeux du groupe, ses dés restent cachés.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function monstreSEveille(array $a): array
    {
        $monstre = (string) ($a['monstre'] ?? 'Une créature');

        $texte = match ($a['cause'] ?? null) {
            'attaque' => "{$monstre} s'éveille — l'un de ses compagnons vient d'être attaqué",
            'groupe_reuni' => "{$monstre} s'éveille : tous les héros sont réunis dans sa salle",
            'fouille' => "{$monstre} prend vie — un héros fouille le trésor de la salle",
            // LA PLACE PUBLIQUE (mode classique, lot K6).
            'attaquee' => "{$monstre} sort de sa torpeur — on l'attaque",
            'vue_non_deguise' => "{$monstre} vous a repérés : un héros sans déguisement est en vue",
            // FIGURE INACTIVE éveillée par une note (2026-11-20) : la Légion oubliée sort de sa glace.
            'note' => "{$monstre} s'anime et marche sur vous",
            default => "{$monstre} s'éveille",
        };

        return [['texte' => $texte, 'ton' => 'info']];
    }

    /**
     * L'ATTAQUE DE L'ESPRIT (`attaque_mind_monstre`, Borokk, Bellthor) : combien de crânes sur combien de dés, combien
     * de Mind le héros perd, et l'état de choc s'il tombe à 0 — jamais la mort (Q1).
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function attaqueMindMonstre(array $a): array
    {
        $monstre = (string) ($a['monstre'] ?? 'Le monstre');
        $cible = (string) ($a['cible']['nom'] ?? 'un héros');
        $perdus = (int) ($a['perdus'] ?? 0);
        $nbDes = count((array) ($a['des'] ?? []));
        $cranes = (int) ($a['cranes'] ?? 0);

        if ($perdus === 0) {
            return [['texte' => "{$monstre} sonde l'esprit de {$cible} : {$cranes} crâne(s) sur {$nbDes} dé(s), rien ne cède", 'ton' => 'pare']];
        }

        $lignes = [['texte' => "{$monstre} attaque l'esprit de {$cible} : {$cranes} crâne(s) sur {$nbDes} dé(s), −{$perdus} Mind", 'ton' => 'subit']];

        if (! empty($a['choc'])) {
            $lignes[] = ['texte' => "{$cible} est en état de choc", 'ton' => 'chute'];
        }

        return $lignes;
    }

    /** @return list<array{texte: string, ton: string}> */
    private function soinAllie(array $a, string $acteurNom): array
    {
        $cible = (string) ($a['cible']['nom'] ?? 'un compagnon');
        $rendus = (int) ($a['soin_pv_body'] ?? 0);
        $de = isset($a['de']) ? ' (dé '.(int) $a['de'].')' : '';

        return [[
            'texte' => "{$acteurNom} soigne {$cible} : +{$rendus} PV de Body{$de}"
                .(isset($a['pv_body_apres']) ? " — {$cible} est à ".(int) $a['pv_body_apres'].' PV' : '')
                .(! empty($a['releve']) ? ' et se relève' : ''),
            'ton' => 'succes',
        ]];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function tunnelier(string $acteurNom): array
    {
        return [[
            'texte' => "{$acteurNom} traverse la pierre pendant ce tour — l'effet de Traverser la Pierre, au prix de son action",
            'ton' => 'succes',
        ]];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function sortRecupere(array $a, string $acteurNom): array
    {
        $sort = (string) ($a['sort_recupere']['nom'] ?? 'un sort');

        // Mémoire parfaite (magicien, lot B) : un geste libre. Ni le tour ni l'action ne sont sacrifiés, et le fil le dit.
        if (! empty($a['geste_libre'])) {
            return [['texte' => "{$acteurNom} retrouve « {$sort} » d'un geste libre — sans perdre son tour ni son action", 'ton' => 'succes']];
        }

        // Concentration sacrifie le TOUR ; le Prix du pacte paie 1 PV de Body — la
        // phrase dit lequel des deux a été payé, c'est toute la différence.
        if (isset($a['pv_body_paye'])) {
            return [[
                'texte' => "{$acteurNom} paie ".(int) $a['pv_body_paye']." PV de Body et retrouve « {$sort} »"
                    .(isset($a['pv_body_apres']) ? ' ('.(int) $a['pv_body_apres'].' PV restants)' : ''),
                'ton' => 'subit',
            ]];
        }

        return [['texte' => "{$acteurNom} se concentre et retrouve « {$sort} » — son tour est sacrifié", 'ton' => 'succes']];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function ecartDuBloc(array $a, string $acteurNom): array
    {
        return [$this->info("{$acteurNom} s'écarte du bloc qui s'abat"
            .(isset($a['vers']['x']) ? ' ('.(int) $a['vers']['x'].', '.(int) $a['vers']['y'].')' : ''))];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function vote(array $a, string $acteurNom, string $proposition): array
    {
        return [$this->info("{$acteurNom} {$proposition} — un vote du groupe est ouvert")];
    }

    /**
     * La poussée DIT pourquoi la figure ne recule pas (2026-10-17) : la phrase est bâtie
     * sur les ingrédients publiés par le résolveur — succès obtenus (`jet.succes`), requis
     * (`jet.difficulte`), issue (`jet.issue`) et `motif` — jamais sur une devinette.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function poussee(array $a, string $acteurNom): array
    {
        $cible = (string) ($a['cible']['nom'] ?? 'la créature');
        $succes = (int) ($a['jet']['succes'] ?? 0);
        $requis = (int) ($a['jet']['difficulte'] ?? 0);

        if (! empty($a['repoussee'])) {
            return [['texte' => "{$acteurNom} repousse {$cible} d'une case ({$succes} succès, {$requis} requis)", 'ton' => 'succes']];
        }

        // Le jet a atteint le requis, mais la case de recul est prise : rien ne bouge.
        if (($a['motif'] ?? null) === 'case_bloquee') {
            return [['texte' => "{$acteurNom} pousse {$cible}, mais la case derrière est occupée — {$cible} ne recule pas ({$succes} succès, {$requis} requis)", 'ton' => 'echec']];
        }

        // Le jet n'a pas atteint le requis. « Raté de peu » nomme le quasi-échec : c'est un
        // ÉCHEC sec (P4 tranchée le 2026-10-19), jamais une réussite à coût.
        $mixte = ($a['jet']['issue'] ?? null) === 'reussite_mixte' ? ', raté de peu' : '';

        return [['texte' => "{$acteurNom} s'arc-boute contre {$cible} : {$succes} succès sur {$requis}{$mixte} — {$cible} ne recule pas", 'ton' => 'echec']];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function breuvageDissipe(array $a): array
    {
        return [$this->info((string) ($a['texte'] ?? "Un effet d'objet se dissipe"))];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function attaqueSupplementairePerdue(array $a): array
    {
        return [$this->info((string) ($a['texte'] ?? 'Une attaque supplémentaire est perdue'))];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function ouvrirPorte(array $a, string $acteurNom): array
    {
        return [['texte' => "{$acteurNom} ouvre une porte".(($a['cause'] ?? 'main') === 'cle' ? ' avec une clé' : ''), 'ton' => 'info']];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function oracleSalle(array $a, string $acteurNom): array
    {
        $n = count((array) ($a['salles_revelees'] ?? []));

        return [[
            'texte' => "{$acteurNom} consulte l'Oracle : ".($n > 0
                ? $n.' salle'.($n > 1 ? 's se dévoilent' : ' se dévoile')
                : 'rien de plus à voir'),
            'ton' => 'info',
        ]];
    }

    /**
     * SOURIS FAMILIÈRE (The Crypt of Perpetual Darkness, chantier EXT-CRYPTE, 2026-10-23) : la souris file derrière la
     * porte. Le message nomme ce qui se trouve dans la salle DERRIÈRE — c'est l'information que le livret promet.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function lacherSouris(array $a, string $acteurNom): array
    {
        $monstres = array_values(array_map('strval', (array) ($a['monstres'] ?? [])));
        $meubles = array_values(array_map('strval', (array) ($a['meubles'] ?? [])));

        $lignes = [[
            'texte' => "{$acteurNom} lâche la souris familière devant une porte close : elle file derrière, sans l'ouvrir",
            'ton' => 'info',
        ]];

        $lignes[] = ['texte' => 'Derrière : '
            .($monstres === [] ? 'aucun monstre' : count($monstres).' monstre'.(count($monstres) > 1 ? 's' : '').' ('.implode(', ', $monstres).')')
            .', '
            .($meubles === [] ? 'aucun meuble' : count($meubles).' meuble'.(count($meubles) > 1 ? 's' : '').' ('.implode(', ', $meubles).')'),
            'ton' => 'info',
        ];

        if (! empty($a['souris_epuisee'])) {
            $lignes[] = ['texte' => 'La souris a fini son message : elle s\'enfuit et se brise', 'ton' => 'info'];
        }

        return $lignes;
    }

    /** @return list<array{texte: string, ton: string}> */
    private function detacherRejetons(array $a, string $acteurNom): array
    {
        $cible = (string) ($a['cible']['nom'] ?? 'un compagnon');
        $n = (int) ($a['retires'] ?? 0);

        return [[
            'texte' => $n > 0
                ? "{$acteurNom} arrache {$n} rejeton".($n > 1 ? 's' : '')." à {$cible} — il en reste ".(int) ($a['restants'] ?? 0)
                : "{$acteurNom} s'acharne sur les rejetons de {$cible} — aucun ne lâche prise",
            'ton' => $n > 0 ? 'succes' : 'echec',
        ]];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function briserGlace(array $a): array
    {
        $qui = (string) ($a['personnage'] ?? 'Un héros');

        return [! empty($a['brisee'])
            ? ['texte' => "{$qui} fait voler le mur de glace en éclats", 'ton' => 'succes']
            : ['texte' => "{$qui} entame le mur de glace — il tient encore", 'ton' => 'info']];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function allie(array $a, string $quoi): array
    {
        return [$this->info(((string) ($a['allie'] ?? 'Un allié')).' '.$quoi)];
    }

    /**
     * Un sbire sous le contrôle de la Baguette d'Os : il avance ou il frappe un autre monstre.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function sbireControle(array $a): array
    {
        $sbire = (string) ($a['nom'] ?? 'Un sbire');
        $maitre = (string) ($a['maitre'] ?? 'un héros');
        $cible = (string) ($a['cible']['nom'] ?? 'un monstre');

        if (empty($a['attaque'])) {
            return [$this->info("{$sbire}, aux ordres de {$maitre}, avance vers {$cible}")];
        }

        $degats = (int) ($a['degats'] ?? 0);

        if (! empty($a['cible_vaincue'])) {
            return [['texte' => "{$sbire}, aux ordres de {$maitre}, terrasse {$cible} !".$this->detailDes($a), 'ton' => 'mort']];
        }

        if ($degats > 0) {
            return [['texte' => "{$sbire}, aux ordres de {$maitre}, frappe {$cible} (−{$degats} PV)".$this->detailDes($a), 'ton' => 'degats']];
        }

        return [(int) ($a['touches'] ?? 0) === 0
            ? ['texte' => "{$sbire}, aux ordres de {$maitre}, manque {$cible}".$this->detailDes($a), 'ton' => 'echec']
            : ['texte' => "{$cible} pare le coup de {$sbire}".$this->detailDes($a), 'ton' => 'pare']];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function captifLibere(array $a): array
    {
        $qui = (string) ($a['personnage'] ?? 'Un héros');
        $captif = (string) ($a['allie'] ?? 'le captif');

        return [[
            'texte' => ($a['mode'] ?? null) === 'escorte'
                ? "{$qui} libère {$captif} — il le prend en charge, à escorter jusqu'à la sortie"
                : "{$qui} libère {$captif} — il rejoint le groupe",
            'ton' => 'succes',
        ]];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function captifRepris(array $a): array
    {
        return [[
            'texte' => ((string) ($a['personnage'] ?? 'Son porteur')).' tombe : '
                .((string) ($a['allie'] ?? 'le captif')).' retombe aux mains de ses geôliers',
            'ton' => 'echec',
        ]];
    }

    /**
     * Lot E4 suite — un escorté porté depuis une quête passée, repris dans une quête où il n'a pas de case : il n'a nulle part où
     * retourner, il est perdu pour la campagne (écart nommé : la prison de la pièce D n'est pas modélisée).
     */
    private function captifPerdu(array $a): array
    {
        return [[
            'texte' => ((string) ($a['personnage'] ?? 'Son porteur')).' tombe : '
                .((string) ($a['allie'] ?? 'le captif')).' est emmené, et ne sera pas revu dans cette campagne',
            'ton' => 'echec',
        ]];
    }

    /**
     * Le héros joué par le MJ (*Commandement*) : trois issues, un seul tour perdu pour lui.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function commandement(array $a): array
    {
        $qui = (string) ($a['personnage'] ?? 'Un héros');

        return match ($a['type'] ?? null) {
            'commandement_deplacement' => [['texte' => "{$qui}, commandé par le MJ, avance de force vers ".((string) ($a['vers_allié'] ?? 'un compagnon')), 'ton' => 'subit']],
            'commandement_attaque' => $this->commandementAttaque($a, $qui),
            default => [$this->info("{$qui} est commandé par le MJ — mais n'a personne à qui s'en prendre")],
        };
    }

    /** @return list<array{texte: string, ton: string}> */
    private function commandementAttaque(array $a, string $qui): array
    {
        $cible = (string) ($a['cible']['nom'] ?? 'un compagnon');
        $degats = (int) ($a['degats'] ?? 0);
        $des = $this->detailDes($a);

        if ($degats <= 0) {
            return [(int) ($a['touches'] ?? 0) === 0
                ? ['texte' => "{$qui}, commandé par le MJ, frappe {$cible} — et le manque{$des}", 'ton' => 'echec']
                : ['texte' => "{$cible} pare le coup de {$qui}, commandé par le MJ{$des}", 'ton' => 'pare']];
        }

        $lignes = [['texte' => "{$qui}, commandé par le MJ, frappe {$cible} (−{$degats} PV){$des}", 'ton' => 'subit']];

        if (! empty($a['cible_tombee'])) {
            $lignes[] = ['texte' => "{$cible} s'effondre !", 'ton' => 'chute'];
        }

        return $lignes;
    }

    /** @return list<array{texte: string, ton: string}> */
    private function deplacementMonstre(array $a): array
    {
        $monstre = (string) ($a['monstre'] ?? 'Un monstre');
        $n = count((array) ($a['chemin'] ?? []));
        $cases = $n.' case'.($n > 1 ? 's' : '');

        // TRAPPE DE TÉLÉPORTATION (EXT-CARTE2) : « any hero or monster landing on one of these squares
        // immediately moves to the other » — le monstre ressort ailleurs, et son tour s'achève (pas de frappe).
        if (! empty($a['teleportation']['vers'])) {
            return [$this->info("{$monstre} avance de {$cases}, entre dans une trappe de téléportation et ressort ailleurs — son tour s'achève")];
        }

        // Draconic Flight (First Light) : chaque jambe dit où elle en est dans le tour — « prend son vol »
        // avant l'action, « achève son vol » après (ou seule, si rien ne s'est joué sur le trajet).
        if (! empty($a['vol']) && $n > 0) {
            return [$this->info(match ($a['jambe'] ?? null) {
                1 => "{$monstre} prend son vol — {$cases}",
                2 => "{$monstre} achève son vol — {$cases}",
                default => "{$monstre} fond en vol et avance de {$cases}",
            })];
        }

        return [$this->info($n > 0
            ? "{$monstre} avance de {$cases}"
            : "{$monstre} ne peut pas avancer")];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function repliTireur(array $a): array
    {
        $n = count((array) ($a['chemin'] ?? []));

        return [$this->info(((string) ($a['monstre'] ?? 'Un tireur')).' recule'.($n > 0 ? " de {$n} case".($n > 1 ? 's' : '') : '').' pour garder ses distances')];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function monstreReveille(array $a): array
    {
        $des = empty($a['des_rupture']) ? '' : ' · dés '.implode(', ', (array) $a['des_rupture']);

        return [['texte' => ((string) ($a['monstre'] ?? 'Le monstre')).' se réveille — le sort est rompu'.$des, 'ton' => 'info']];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function etreinteMaintenue(array $a): array
    {
        return [['texte' => ((string) ($a['monstre'] ?? 'Le monstre')).' resserre son étreinte sur '.((string) ($a['cible']['nom'] ?? 'sa proie')), 'ton' => 'subit']];
    }

    /**
     * La Frappe de zone d'un monstre : tous les héros au contact, chacun sa défense.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function frappeDeZone(array $a): array
    {
        $monstre = (string) ($a['monstre'] ?? 'Le monstre');
        $lignes = [['texte' => "{$monstre} frappe d'un grand coup tous les héros à son contact", 'ton' => 'subit']];

        foreach ((array) ($a['resultats'] ?? []) as $r) {
            $cible = (string) ($r['cible']['nom'] ?? 'un héros');
            $degats = (int) ($r['degats'] ?? 0);

            if (! empty($r['cible_tombee'])) {
                $lignes[] = ['texte' => "{$cible} s'effondre !", 'ton' => 'chute'];
            } elseif ($degats > 0) {
                $lignes[] = ['texte' => "{$cible} encaisse −{$degats} PV", 'ton' => 'subit'];
            } else {
                $lignes[] = ['texte' => "{$cible} pare le coup", 'ton' => 'pare'];
            }

            foreach ($this->lignesConditionsPosees($r, $cible) as $ligne) {
                $lignes[] = $ligne;
            }
        }

        return $lignes;
    }

    /**
     * Les conditions qu'un COUP de monstre a posées sur son héros (`conditions_posees`,
     * décidées par le serveur : voir `MoteurDread::conditionPosee()`) — « Brokk est
     * Envenimé — paralysé par le venin : … ». Le nom et la description viennent du
     * catalogue ; ici on ne fait que les rendre.
     *
     * @param  array<string, mixed>  $a  l'attaque (ou le résultat d'une cible de zone)
     * @return list<array{texte: string, ton: string}>
     */
    private function lignesConditionsPosees(array $a, string $cible): array
    {
        $lignes = [];

        foreach ((array) ($a['conditions_posees'] ?? []) as $condition) {
            if (! is_array($condition) || ($condition['nom'] ?? '') === '') {
                continue;
            }

            $description = trim((string) ($condition['description'] ?? ''), " \t\n\r.");
            $description = $description === '' ? '' : ' — '.mb_strtolower(mb_substr($description, 0, 1)).mb_substr($description, 1);

            $lignes[] = ['texte' => "{$cible} est {$condition['nom']}{$description}", 'ton' => 'subit'];
        }

        return $lignes;
    }

    /** @return list<array{texte: string, ton: string}> */
    private function capaciteDread(array $a): array
    {
        $monstre = (string) ($a['monstre'] ?? 'Le boss');
        $n = count((array) ($a['invoques'] ?? []));

        return [[
            'texte' => $n === 0
                ? "{$monstre} appelle des renforts — l'appel reste sans réponse"
                : "{$monstre} appelle des renforts : {$n} créature".($n > 1 ? 's' : '').' surgi'.($n > 1 ? 'ssent' : 't'),
            'ton' => $n === 0 ? 'echec' : 'degats',
        ]];
    }

    /**
     * Une figure CACHÉE paraît à la vue d'un héros (Dread Skull). Le tir qu'elle joue aussitôt
     * est une action imbriquée (`action`), étalée par `ligneAction()` juste après cette ligne.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function apparitionALaVue(array $a): array
    {
        $qui = isset($a['declencheur']['nom']) ? ' — '.$a['declencheur']['nom'].' vient de la voir' : '';

        return [['texte' => ((string) ($a['monstre'] ?? 'Une figure')).' paraît'.$qui.' : elle tire aussitôt', 'ton' => 'degats']];
    }

    /**
     * Le SILENCING SNARE de la Deathspinner : qui, sur qui, quel sort — « sans action ». Le sort
     * lui-même (dés, dégâts, chute) suit sur sa propre ligne, c'est le payload `sort_dread` habituel.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function filetSilencieux(array $a): array
    {
        return [['texte' => ((string) ($a['monstre'] ?? 'La créature')).' tisse son filet : '
            .((string) ($a['cible']['nom'] ?? 'un héros')).' finit son tour sous son regard — '
            .((string) ($a['sort'] ?? 'un sort')).', sans action', 'ton' => 'subit']];
    }

    /**
     * Le SOUFFLE DU CONSTRUIT du Golem de Forge : une ligne d'annonce, puis une par héros pris — les
     * dés rouges, ce qui a été annulé, ce qui reste.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function souffleDuConstruit(array $a): array
    {
        $monstre = (string) ($a['monstre'] ?? 'Le Golem');
        $resultats = array_values(array_filter((array) ($a['resultats'] ?? []), 'is_array'));
        $n = count($resultats);
        $lignes = [['texte' => "{$monstre} exhale son Souffle du Construit sur toute la salle : {$n} héros pris dans le souffle", 'ton' => 'subit']];

        foreach ($resultats as $r) {
            $cible = (string) ($r['cible']['nom'] ?? 'un héros');
            $degats = (int) ($r['degats'] ?? 0);
            $des = ' · dés rouges '.implode(', ', (array) ($r['des_rouges'] ?? []));
            $annules = (int) ($r['degats_annules'] ?? 0);

            if (! empty($r['cible_tombee'])) {
                $lignes[] = ['texte' => "{$cible} s'effondre sous le souffle (−{$degats} PV){$des}", 'ton' => 'chute'];
            } elseif ($degats > 0) {
                $lignes[] = ['texte' => "{$cible} encaisse −{$degats} PV".($annules > 0 ? " ({$annules} annulé".($annules > 1 ? 's' : '').' par les dés)' : '').$des, 'ton' => 'subit'];
            } else {
                $lignes[] = ['texte' => "{$cible} résiste au souffle : tout est annulé{$des}", 'ton' => 'pare'];
            }
        }

        return $lignes;
    }

    /**
     * La VRILLE que le Scion pose à la fin de son tour — ou l'absence de case libre à portée.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function vrillePosee(array $a): array
    {
        $monstre = (string) ($a['monstre'] ?? 'Le Scion');

        if (! is_array($a['vrille'] ?? null)) {
            return [$this->info("{$monstre} cherche où poser une Vrille — aucune case libre à sa portée")];
        }

        return [['texte' => "{$monstre} fait jaillir une Vrille ({$a['vrille']['nom']}) en ({$a['vrille']['x']}, {$a['vrille']['y']})", 'ton' => 'degats']];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function spawn(array $a): array
    {
        return [['texte' => ((string) ($a['monstre'] ?? 'Le monstre')).' engendre '.((string) ($a['engendre']['nom'] ?? 'un rejeton')), 'ton' => 'degats']];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function rejetonAccroche(array $a): array
    {
        $cible = (string) ($a['cible']['nom'] ?? 'un héros');
        $n = (int) ($a['jetons'] ?? 1);

        return [['texte' => ((string) ($a['monstre'] ?? 'Un rejeton'))." s'accroche à {$cible} : {$n} jeton".($n > 1 ? 's' : '').' lui rongent désormais le Body', 'ton' => 'subit']];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function regeneration(array $a): array
    {
        return [$this->info(((string) ($a['monstre'] ?? 'Le monstre')).' se régénère : '.(int) ($a['pv_avant'] ?? 0).' → '.(int) ($a['pv_apres'] ?? 0).' PV')];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function volObjet(array $a): array
    {
        return [['texte' => ((string) ($a['monstre'] ?? 'Le voleur')).' dérobe '.((string) ($a['objet'] ?? 'un objet')).' à '
            .((string) ($a['cible']['nom'] ?? 'un héros')).' et s\'enfuit — à rattraper avant qu\'il ne disparaisse de la vue', 'ton' => 'subit']];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function objetPerdu(array $a): array
    {
        $cible = $a['cible']['nom'] ?? null;

        // Lot E4 (mode classique) : la quête a un repaire des voleurs — l'objet y est entreposé, pas perdu.
        if (isset($a['repaire'])) {
            return [['texte' => ((string) ($a['monstre'] ?? 'Le voleur')).' s\'échappe avec '.((string) ($a['objet'] ?? 'l\'objet volé'))
                .($cible !== null ? " de {$cible}" : '').(isset($a['repaire']['case'])
                    ? ' : il l\'abandonne dans sa cachette, on pourra l\'y reprendre'
                    : ' : il l\'emporte dans son repaire'), 'ton' => 'echec']];
        }

        return [['texte' => ((string) ($a['objet'] ?? 'L\'objet volé')).($cible !== null ? " de {$cible}" : '').' est perdu pour de bon : '
            .((string) ($a['monstre'] ?? 'le voleur')).' est sorti de la vue des héros', 'ton' => 'echec']];
    }

    /**
     * La détection de la Potion de vision, seule à n'être dite par rien d'autre.
     * La fouille (ligne du `jet`) et l'Œil du mineur (popup du talent) se disent
     * déjà : pas de seconde phrase pour eux.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function detectionEnVue(array $a): array
    {
        if (($a['methode'] ?? null) !== 'clairvoyance') {
            return [];
        }

        $qui = (string) ($a['personnage'] ?? 'Un héros');
        $pieges = count((array) ($a['pieges'] ?? []));
        $portes = count((array) ($a['portes'] ?? []));
        $trouve = array_filter([
            $pieges > 0 ? $pieges.' piège'.($pieges > 1 ? 's' : '') : null,
            $portes > 0 ? $portes.' passage'.($portes > 1 ? 's' : '').' secret'.($portes > 1 ? 's' : '') : null,
        ]);

        return [['texte' => "{$qui} voit ".implode(' et ', $trouve).' (Potion de vision)', 'ton' => 'succes']];
    }

    // ------------------------------------------------------------------
    // Verdict Jungle 2026-10-10 §1 — les effets qui S'ÉCOULENT, S'ÉTEIGNENT ou
    // APPARAISSENT sans qu'aucune action ne les retourne.
    // ------------------------------------------------------------------

    /**
     * Une phrase DÉCIDÉE par le moteur (`texte`), rendue telle quelle : fin d'une
     * condition à durée, buff rompu. Jamais re-dérivée ici.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function conditionTerminee(array $a): array
    {
        return [$this->info((string) ($a['texte'] ?? 'Un effet prend fin'))];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function saignement(array $a): array
    {
        return [[
            'texte' => (string) ($a['texte'] ?? ((string) ($a['personnage'] ?? 'Un héros')).' saigne'),
            'ton' => ! empty($a['tombe']) ? 'chute' : ((int) ($a['degats'] ?? 0) > 0 ? 'subit' : 'info'),
        ]];
    }

    /** @return list<array{texte: string, ton: string}> */
    private function sortRegagne(array $a): array
    {
        return [[
            'texte' => (string) ($a['texte'] ?? ((string) ($a['personnage'] ?? 'Un héros')).' retrouve un sort'),
            'ton' => 'succes',
        ]];
    }

    /**
     * La nouvelle forme d'un monstre à phases : le NOM, puis ses statistiques
     * (« Attaque 3 → 4 dés, défense 4 → 5 dés, Body 2/2 ») quand le moteur les a
     * publiées. Sans elles, on ne sait pas pourquoi les dés de Gruulob ont changé.
     *
     * @param  array<string, mixed>  $p  `{avant, apres, stats?, sorts_termines?, flamme?, deplacement?}`
     * @return list<array{texte: string, ton: string}>
     */
    private function lignePhase(array $p): array
    {
        $avant = (string) ($p['avant'] ?? 'La créature');
        $apres = (string) ($p['apres'] ?? 'une autre forme');
        $texte = "{$avant} vacille — et se relève sous une autre forme : {$apres} !";

        $stats = (array) ($p['stats'] ?? []);

        if ($stats !== []) {
            $a0 = (array) ($stats['avant'] ?? []);
            $a1 = (array) ($stats['apres'] ?? []);
            $morceaux = [];

            foreach (['attaque' => 'attaque', 'defense' => 'défense'] as $cle => $mot) {
                if (isset($a1[$cle])) {
                    $morceaux[] = isset($a0[$cle]) && (int) $a0[$cle] !== (int) $a1[$cle]
                        ? "{$mot} ".(int) $a0[$cle].' → '.(int) $a1[$cle].' dés'
                        : "{$mot} ".(int) $a1[$cle].' dés';
                }
            }

            if (isset($a1['pv_body'])) {
                $morceaux[] = 'Body '.(int) $a1['pv_body'].'/'.(int) ($a1['pv_body_max'] ?? $a1['pv_body']);
            }

            if ($morceaux !== []) {
                $texte .= ' ('.ucfirst(implode(', ', $morceaux)).')';
            }
        }

        $lignes = [$this->info($texte)];

        // Faute de place sur l'ancre, la forme se pose ailleurs (`deplacement`, écrit par `MoteurDegats`) : la table le dit,
        // pour que la figure qui change de case ne bouge pas en silence.
        if (is_array($p['deplacement'] ?? null)) {
            $lignes[] = $this->info("Faute de place sur sa case, {$apres} se pose sur les cases libres les plus proches.");
        }

        // Une forme de la pioche de Qwindrak : les sorts actifs sur elle cessent — dit, pas seulement fait.
        $sorts = array_values(array_filter(array_map('strval', (array) ($p['sorts_termines'] ?? []))));

        if ($sorts !== []) {
            $lignes[] = $this->info('Les sorts actifs sur lui cessent : '.implode(', ', $sorts).'.');
        }

        if (is_array($p['flamme'] ?? null)) {
            array_push($lignes, ...$this->ligneFlammeDuDread($p['flamme']));
        }

        return $lignes;
    }

    /**
     * La flamme du Dread à l'arrivée du Dragon : une ligne par héros de la salle, avec son dé rouge — « dé 2 :
     * −1 PV » — pour que la table voie le dé qui a blessé, et pas seulement le total.
     *
     * @param  array<string, mixed>  $f  `{monstre, instance_id, resultats}`
     * @return list<array{texte: string, ton: string}>
     */
    private function ligneFlammeDuDread(array $f): array
    {
        $resultats = array_values(array_filter((array) ($f['resultats'] ?? []), 'is_array'));

        if ($resultats === []) {
            return [$this->info('La flamme du Dread ne trouve personne dans la salle.')];
        }

        $lignes = [$this->info('La flamme du Dread : chaque héros de la salle lance un dé rouge, 3 ou moins le blesse.')];

        foreach ($resultats as $r) {
            $nom = (string) ($r['cible']['nom'] ?? 'un héros');
            $face = (int) ($r['des_rouges'][0] ?? 0);
            $degats = (int) ($r['degats'] ?? 0);
            $issue = ! empty($r['cible_tombee']) ? 'tombe'
                : ($degats > 0 ? "−{$degats} PV" : 'indemne');

            $lignes[] = $this->info("{$nom} : dé {$face}, {$issue}.");
        }

        return $lignes;
    }

    /**
     * Le type `changement_phase` journalisé À PART par `MoteurDegats` : la même
     * annonce que la clé `changement_phase` d'une action, pour les appelants qui ne
     * la relaient pas (piège, terrain, faveur) et pour la reconnexion.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function changementPhaseJournalise(array $a): array
    {
        return $this->lignePhase((array) ($a['phase'] ?? $a['changement_phase'] ?? []));
    }

    /**
     * Une défense à usage unique d'un monstre, journalisée à part (le monstre y est
     * NOMMÉ, là où la clé `reaction_monstre` d'une action dit « la créature »).
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function reactionMonstreJournalisee(array $a): array
    {
        $nom = (string) ($a['nom'] ?? 'La créature');

        return [$this->info(match ($a['mecanique'] ?? null) {
            'ignore_degats_attaque' => "{$nom} ignore intégralement le coup — une défense à usage unique vient de jouer",
            'increvable_une_fois' => "{$nom} s'effondre… et tient debout à 1 PV, une seule fois",
            // Lot E2 (Morcar q. 2 D, q. 7 B) : le plancher de Corps d'une figure d'auteur.
            'increvable' => "{$nom} encaisse le coup… et reste debout à 1 PV : rien ne peut l'abattre pour l'instant",
            'sacrifice_de_vrille' => "{$nom} s'effondre… sacrifie ".((string) ($a['sacrifice']['nom'] ?? 'une de ses Vrilles'))." et tient debout à 1 PV",
            'jeton_ombre' => "Le coup est absorbé par un jeton d'ombre — {$nom} ne perd rien",
            // Magrian (Rise of the Dread Moon p. 33) : le coup qui l'achèverait retombe sur un héros en vue.
            'reflexion' => "{$nom} renvoie le coup sur ".((string) ($a['cible']['nom'] ?? 'un héros en vue'))." — il ne perd rien, une défense à usage unique vient de jouer",
            // Terror (p. 33) : intouchable pour le héros dont c'est le tour, jusqu'à la fin de ce tour.
            'terreur' => "{$nom} est terrorisé : ".((string) ($a['cible']['nom'] ?? 'le héros'))." ne peut ni le frapper ni lui jeter un sort ce tour-ci",
            // Shift Reality (p. 33) : un sort de Dread de son répertoire, au début du tour du MJ.
            'realite_decalee' => "{$nom} déforme la réalité et lance ".((string) ($a['sort'] ?? 'un sort de Dread')),
            default => "{$nom} active une défense à usage unique",
        })];
    }

    /**
     * La signature d'un doublon : ce que le PARENT d'une annonce autonome porte déjà
     * dans son propre JSON. `null` = ce type n'a pas de parent possible.
     *
     * @param  array<string, mixed>  $a
     */
    private function signatureDeDoublon(array $a): ?string
    {
        return match ($a['type'] ?? null) {
            'changement_phase' => '"avant":'.json_encode((string) ($a['phase']['avant'] ?? $a['changement_phase']['avant'] ?? ''), JSON_UNESCAPED_UNICODE)
                .',"apres":'.json_encode((string) ($a['phase']['apres'] ?? $a['changement_phase']['apres'] ?? ''), JSON_UNESCAPED_UNICODE),
            'reaction_monstre' => '"reaction_monstre":'.json_encode((string) ($a['mecanique'] ?? ''), JSON_UNESCAPED_UNICODE),
            default => null,
        };
    }

    /**
     * Les créatures d'une salle qui vient de se dévoiler — et le BOSS, qu'on ne peut
     * pas laisser entrer sans un mot.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function monstresReveles(array $a): array
    {
        return [[
            'texte' => (string) ($a['texte'] ?? 'Des créatures se dévoilent'),
            'ton' => ! empty($a['boss']) ? 'degats' : 'info',
        ]];
    }

    /**
     * La résolution d'un VOTE : le résultat et ce qu'il a fait (ou NON fait). Le
     * texte est décidé par `VoteGroupe`.
     *
     * @return list<array{texte: string, ton: string}>
     */
    /**
     * MODE CLASSIQUE : la récompense d'une quête construite, versée aux BOURSES des héros
     * (`FinDeQueteConstruite::regler()`). Une ligne, qui dit qui reçoit combien.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function recompenseQuete(array $a): array
    {
        $parts = collect((array) ($a['parts'] ?? []))
            ->map(fn (array $p) => ($p['nom'] ?? 'Un héros').' +'.(int) ($p['or'] ?? 0))
            ->implode(', ');

        $lignes = (int) ($a['total'] ?? 0) > 0
            ? [['texte' => 'Récompense de la quête : '.(int) ($a['total'] ?? 0).' pièces d\'or ('.$parts.')', 'ton' => 'succes']]
            : [];
        // Lot E1 : les objets remis en récompense, un par ligne.
        foreach ((array) ($a['objets'] ?? []) as $o) {
            $lignes[] = ['texte' => 'Récompense de la quête : '.($o['nom'] ?? 'un héros').' reçoit '.($o['objet'] ?? 'un objet'), 'ton' => 'succes'];
        }

        return $lignes;
    }

    /**
     * NOTE DE QUÊTE (mode classique, `NotesDeQuete`) : une ligne par effet, dans l'ordre où l'auteur les a écrits.
     * Le TEXTE lu à la table est dit tel quel ; le drapeau, lui, ne se raconte pas — il se lit plus tard.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function noteDeQuete(array $a): array
    {
        $heros = (string) ($a['personnage'] ?? 'Le groupe');
        $lignes = [];

        foreach ((array) ($a['effets'] ?? []) as $effet) {
            switch ($effet['effet'] ?? null) {
                case 'texte':
                    if (trim((string) ($effet['texte'] ?? '')) !== '') {
                        $lignes[] = ['texte' => (string) $effet['texte'], 'ton' => 'info'];
                    }
                    break;
                case 'or':
                    if ((int) ($effet['or'] ?? 0) > 0) {
                        $parts = (array) ($effet['parts'] ?? []);
                        $lignes[] = [
                            'texte' => count($parts) > 1 && ($effet['partage'] ?? null) === 'par_heros'
                                ? 'Chaque héros reçoit '.(int) $effet['or'].' pièces d\'or ('.collect($parts)->map(fn (array $p) => ($p['nom'] ?? 'Un héros').' +'.(int) ($p['or'] ?? 0))->implode(', ').')'
                                : (count($parts) > 1
                                ? 'Le groupe trouve '.(int) $effet['or'].' pièces d\'or ('.collect($parts)->map(fn (array $p) => ($p['nom'] ?? 'Un héros').' +'.(int) ($p['or'] ?? 0))->implode(', ').')'
                                : "{$heros} trouve ".(int) $effet['or'].' pièces d\'or'),
                            'ton' => 'tresor',
                        ];
                    }
                    break;
                // Lot E1 : retirer une figure, un meuble, un bloc ; murer une porte.
                case 'retirer':
                    foreach ((array) ($effet['retires'] ?? []) as $nom) {
                        $lignes[] = ['texte' => "{$nom} quitte le plateau", 'ton' => 'info'];
                    }
                    break;
                case 'retirer_meuble':
                    if (! empty($effet['retire'])) {
                        $lignes[] = ['texte' => ($effet['nom'] ?? 'Le meuble').' disparaît', 'ton' => 'info'];
                    }
                    break;
                // Lot E4 (*Crypt of Perpetual Darkness*) : le meuble glisse d'une case et dégage ce qu'il cachait ; ou sa case
                // d'arrivée n'est pas libre, et la note reste armée (`NotesDeQuete::annonceGlissadeBloquee()`).
                case 'glisser_meuble':
                    $nomMeuble = (string) ($effet['nom'] ?? 'Le meuble');
                    if (! empty($effet['glisse'])) {
                        $dx = (int) ($effet['vers']['x'] ?? 0) - (int) ($effet['de']['x'] ?? 0);
                        $dy = (int) ($effet['vers']['y'] ?? 0) - (int) ($effet['de']['y'] ?? 0);
                        $cap = match (true) {
                            $dy < 0 => 'vers le nord',
                            $dx > 0 => 'vers l\'est',
                            $dy > 0 => 'vers le sud',
                            default => 'vers l\'ouest',
                        };
                        $lignes[] = ['texte' => "{$nomMeuble} glisse d'une case {$cap}", 'ton' => 'info'];
                    } elseif (($effet['raison'] ?? null) !== 'detruit') {
                        $lignes[] = ['texte' => "{$nomMeuble} ne bouge pas : sa case d'arrivée n'est pas libre", 'ton' => 'info'];
                    }
                    break;
                case 'murer_porte':
                    if (! empty($effet['muree'])) {
                        $lignes[] = ['texte' => 'Une porte se ferme et disparaît dans le mur !', 'ton' => 'subit'];
                    }
                    break;
                case 'declencher_piege':
                    // Le déclenchement s'annonce lui-même (le fil du piège) : rien à redire ici.
                    break;
                case 'errants':
                    $noms = (array) ($effet['monstres'] ?? []);
                    $lignes[] = isset($effet['rejetons'])
                        ? ['texte' => JournalCombat::rejetonsPoses((array) $effet['rejetons'], $heros), 'ton' => 'subit']
                        : ($noms !== []
                        ? ['texte' => implode(', ', $noms).(count($noms) > 1 ? ' surgissent' : ' surgit').' de nulle part !', 'ton' => 'subit']
                        // Un errant TIRÉ qui n'a pas pu surgir n'est pas « aucun monstre ne rôde » : la raison est dite (lot E4, remarque 7).
                        : (! empty($effet['indisponible'])
                            ? ['texte' => ucfirst(JournalCombat::errantNonPlace((string) ($effet['errant_raison'] ?? ''))), 'ton' => 'info']
                            : ['texte' => 'Rien ne surgit : aucun monstre errant ne rôde', 'ton' => 'info']));
                    break;
                // Lot E2 (*First Light* q. 6) : la bataille s'ouvre.
                case 'bataille':
                    $lignes[] = ['texte' => 'La bataille s\'engage : '.implode(', ', (array) ($effet['heros'] ?? [])).' aux ordres des héros, contre '
                        .implode(', ', (array) ($effet['zargon'] ?? [])).' — chaque héros dirige un guerrier à son tour', 'ton' => 'info'];
                    break;
                // Lot E2 (*First Light* q. 4 B) : quatre cartes d'équipement, la moins chère gardée.
                case 'equipement_le_moins_cher':
                    if (($effet['garde'] ?? null) !== null) {
                        $lignes[] = ['texte' => ($effet['nom'] ?? $heros).' retourne '.implode(', ', (array) ($effet['cartes'] ?? [])).' et garde la moins chère : '.$effet['garde'], 'ton' => 'tresor'];
                    }
                    break;
                // Lot E2 (*First Light* q. 3 C) : l'Oracle bénit, ou marque.
                case 'oracle':
                    if (($effet['don'] ?? null) !== null) {
                        $lignes[] = ($effet['don'] === 'malediction')
                            ? ['texte' => ($effet['nom'] ?? $heros).' reçoit la Malédiction de l\'Oracle : la marque de Zargon', 'ton' => 'subit']
                            : ['texte' => ($effet['nom'] ?? $heros).' reçoit la Bénédiction de l\'Oracle', 'ton' => 'succes'];
                    }
                    break;
                // Lot E2 (*Wizards of Morcar* q. 3 A) : les cartes tirées, au choix du héros.
                case 'cartes_au_choix':
                    $lignes[] = (array) ($effet['cartes'] ?? []) !== []
                        ? (count((array) $effet['cartes']) === 1
                            ? ['texte' => ($effet['nom'] ?? $heros).' tire une carte du paquet : '.$effet['cartes'][0], 'ton' => 'tresor']
                            : ['texte' => ($effet['nom'] ?? $heros).' tire '.count((array) $effet['cartes']).' cartes : '.implode(' ou ', (array) $effet['cartes']).' — à lui d\'en garder une', 'ton' => 'tresor'])
                        : ['texte' => 'Le paquet est vide : aucune carte à tirer', 'ton' => 'info'];
                    break;
                // Lot E2 (*Jungles of Delthrak*, q. 14) : la faille scellée balaie le plateau.
                case 'vaincre_tous':
                    $n = count((array) ($effet['vaincus'] ?? []));
                    $lignes[] = $n > 0
                        ? ['texte' => 'Tous les monstres du plateau s\'effondrent et disparaissent ('.$n.')', 'ton' => 'succes']
                        : ['texte' => 'Aucun monstre ne reste sur le plateau', 'ton' => 'info'];
                    break;
                // Lot E2 (*Jungles of Delthrak*, les cocons) : des Spawnling sur la fiche du héros, son tour s'arrête.
                case 'rejetons':
                    $lignes[] = ['texte' => JournalCombat::rejetonsPoses($effet, $heros), 'ton' => 'subit'];
                    break;
                case 'arreter':
                    $lignes[] = ['texte' => "{$heros} s'arrête net", 'ton' => 'subit'];
                    break;
                case 'voler':
                    $lignes[] = ! empty($effet['vole'])
                        ? ['texte' => ($effet['victime'] ?? $heros)." se fait voler : {$effet['vole']}", 'ton' => 'degats']
                        : ['texte' => 'Une main furtive ne trouve rien à prendre', 'ton' => 'info'];
                    break;
                case 'liberer_captif':
                    if (! empty($effet['captif'])) {
                        $lignes[] = ['texte' => "{$effet['captif']} est libéré — il suit {$heros}", 'ton' => 'succes'];
                    }
                    break;
                case 'retirer_bloc':
                    if (! empty($effet['retire'])) {
                        $lignes[] = ['texte' => 'Le passage bloqué se libère', 'ton' => 'info'];
                    }
                    break;
                // Lot E1 : le jet de dés (puis les effets de son issue), l'objet tiré au hasard, le « sinon » d'un objet déjà possédé.
                case 'jet':
                    $lignes[] = ['texte' => "{$heros} lance ".(count((array) ($effet['faces'] ?? [])) > 1 ? 'deux dés' : 'un dé').' : '.(int) ($effet['total'] ?? 0)
                        .(($effet['issue'] ?? null) === null ? ' — rien ne se passe' : ''), 'ton' => 'info'];
                    $lignes = [...$lignes, ...$this->noteDeQuete(['personnage' => $heros, 'effets' => (array) ($effet['effets'] ?? [])])];
                    break;
                case 'objet_au_hasard':
                    $lignes = [...$lignes, ...$this->noteDeQuete(['personnage' => $heros, 'effets' => array_map(fn ($t) => ['effet' => 'objet', ...(array) $t], (array) ($effet['tirages'] ?? []))])];
                    break;
                // Lot E2 (*Jungles of Delthrak*, les cocons) : l'étape du jour, ses effets dessous ; épuisée, on le dit.
                case 'en_ordre':
                    $lignes = ($effet['etape'] ?? null) === null
                        ? [...$lignes, ['texte' => 'Il n\'y a plus rien à trouver', 'ton' => 'info']]
                        : [...$lignes, ...$this->noteDeQuete(['personnage' => $heros, 'effets' => (array) ($effet['effets'] ?? [])])];
                    break;
                case 'objet':
                    if (! empty($effet['effets'])) {
                        $lignes = [...$lignes, ...$this->noteDeQuete(['personnage' => $heros, 'effets' => (array) $effet['effets']])];
                    }
                    if (isset($effet['objet']['nom'])) {
                        $quantite = (int) ($effet['quantite'] ?? 1);
                        $lignes[] = [
                            'texte' => ($effet['receveur'] ?? $heros).' trouve '.$effet['objet']['nom'].($quantite > 1 ? " ×{$quantite}" : '')
                                .(! empty($effet['sac_deborde']) ? ' — son sac déborde' : '')
                                .(! empty($effet['inerte']) ? ' — inutilisable avant la fin de la quête' : ''),
                            'ton' => 'tresor',
                        ];
                    }
                    break;
                case 'apparition':
                    $noms = collect((array) ($effet['monstres'] ?? []))->reject(fn (array $m) => ! empty($m['sans_place']))->pluck('nom');
                    if ($noms->isNotEmpty()) {
                        $lignes[] = ['texte' => $noms->implode(', ').($noms->count() > 1 ? ' surgissent !' : ' surgit !'), 'ton' => 'subit'];
                    }
                    break;
                case 'degats':
                    // Lot E2 (Crypte q. 7 B) : le jet de défense contre N points — la défense pare, le reste blesse.
                    // Lot E2 (First Light q. 6 D) : les dés rouges, chaque 6 ôte un point.
                    if (isset($effet['reduits'])) {
                        $lignes[] = ['texte' => ($effet['nom'] ?? $heros).' lance '.implode(', ', (array) ($effet['des_reduction'] ?? [])).' contre '.(int) ($effet['body'] ?? 0)
                            .' point(s) : '.(int) $effet['reduits'].' six'.((int) ($effet['degats'] ?? 0) > 0 ? ', perd '.(int) $effet['degats'].' point(s) de Corps' : ', indemne'),
                            'ton' => (int) ($effet['degats'] ?? 0) > 0 ? 'degats' : 'succes'];
                    } elseif (isset($effet['pares'])) {
                        $lignes[] = ['texte' => ($effet['nom'] ?? $heros).' se défend contre '.(int) ($effet['body'] ?? 0).' point(s) : '
                            .(int) $effet['pares'].' paré(s)'.((int) ($effet['degats'] ?? 0) > 0 ? ', perd '.(int) $effet['degats'].' point(s) de Corps' : ', indemne'),
                            'ton' => (int) ($effet['degats'] ?? 0) > 0 ? 'degats' : 'succes'];
                    } elseif ((int) ($effet['degats'] ?? 0) > 0) {
                        $lignes[] = ['texte' => ($effet['nom'] ?? $heros).' perd '.(int) $effet['degats'].' point(s) de Corps', 'ton' => 'degats'];
                    }
                    break;
                case 'bloc':
                    // Lot K5b : une case prise ne reçoit rien — l'annonce le dit plutôt que de se taire.
                    $lignes[] = ! empty($effet['tombe'])
                        ? ['texte' => 'Un bloc de pierre s\'abat et ferme le passage', 'ton' => 'subit']
                        : ['texte' => 'Le plafond gronde, mais aucun bloc ne tombe : la case est occupée', 'ton' => 'info'];
                    break;
                case 'teleporter':
                    $lignes[] = ! empty($effet['teleporte'])
                        ? ['texte' => ($effet['nom'] ?? $heros).' disparaît, et reparaît ailleurs', 'ton' => 'subit']
                        : ['texte' => 'Un sortilège cherche une proie à emporter, et n\'en trouve pas', 'ton' => 'info'];
                    break;
                case 'reveler_porte':
                    if (! empty($effet['revelee'])) {
                        $lignes[] = ['texte' => 'Une porte secrète se dévoile', 'ton' => 'info'];
                    } elseif (! empty($effet['deja'])) {
                        $lignes[] = ['texte' => 'La porte '.self::lieuDePorteDeNote($effet).' était déjà révélée', 'ton' => 'info'];
                    }
                    break;
                // Lot K6 (*Dread Moon*) : la réputation, l'offre déclarée, le mercenaire débloqué.
                case 'reputation':
                    if ((int) ($effet['jetons'] ?? 0) !== 0) {
                        $n = (int) $effet['jetons'];
                        $lignes[] = ['texte' => ($n > 0 ? 'Le groupe gagne ' : 'Le groupe perd ').abs($n).' jeton(s) de réputation (total : '.(int) ($effet['total'] ?? 0).')', 'ton' => $n > 0 ? 'succes' : 'subit'];
                    }
                    break;
                case 'offre':
                    $lignes[] = ['texte' => 'Une occasion se présente : '.($effet['libelle'] ?? '…'), 'ton' => 'info'];
                    break;
                case 'debloquer_mercenaire':
                    if (isset($effet['mercenaire'])) {
                        $lignes[] = ['texte' => $effet['mercenaire'].' accepte de servir le groupe : on pourra l\'engager', 'ton' => 'succes'];
                    }
                    break;
                // Lot E2 (*Prophecy of Telor*) : le talisman — sort appris ou oublié, Esprit du livret, objet changé.
                case 'apprendre_sort_dread':
                    if (! empty($effet['appris'])) {
                        $lignes[] = ['texte' => ($effet['nom'] ?? $heros)." apprend le sort de Dread {$effet['sort']} (une fois par quête)", 'ton' => 'subit'];
                    }
                    break;
                case 'oublier_sorts_dread':
                    foreach ((array) ($effet['oublis'] ?? []) as $oubli) {
                        $lignes[] = ['texte' => ($oubli['nom'] ?? 'Un héros').' ne peut plus lancer '.implode(' ni ', (array) ($oubli['sorts'] ?? [])), 'ton' => 'info'];
                    }
                    break;
                case 'esprit':
                    if ((int) ($effet['points'] ?? 0) !== 0) {
                        $n = (int) $effet['points'];
                        $lignes[] = ['texte' => ($effet['nom'] ?? $heros).($n > 0 ? ' gagne ' : ' perd ').abs($n).' point(s) d\'Esprit (total : '
                            .(int) ($effet['pv_mind_max'] ?? 0).')', 'ton' => $n > 0 ? 'subit' : 'degats'];
                    }
                    break;
                case 'esprit_d_origine':
                    foreach ((array) ($effet['retablis'] ?? []) as $retabli) {
                        $lignes[] = ['texte' => ($retabli['nom'] ?? 'Un héros').' retrouve son Esprit d\'avant ('.(int) ($retabli['pv_mind'] ?? 0).')', 'ton' => 'succes'];
                    }
                    break;
                // Lot E4 (*Jungles of Delthrak* q. 11 E) : le maximum gagné par une note ou un geste, et le maximum repris.
                case 'maximum':
                    if ((int) ($effet['body'] ?? 0) + (int) ($effet['mind'] ?? 0) > 0) {
                        $gains = array_filter([(int) ($effet['body'] ?? 0) > 0 ? '+'.(int) $effet['body'].' Corps' : null,
                            (int) ($effet['mind'] ?? 0) > 0 ? '+'.(int) $effet['mind'].' Esprit' : null]);
                        $lignes[] = ['texte' => ($effet['nom'] ?? $heros).' gagne '.implode(' et ', $gains).' au maximum (Corps '
                            .(int) ($effet['pv_body_max'] ?? 0).', Esprit '.(int) ($effet['pv_mind_max'] ?? 0).')', 'ton' => 'succes'];
                    }
                    break;
                case 'reprendre_maximum':
                    if ((int) ($effet['body'] ?? 0) + (int) ($effet['mind'] ?? 0) > 0) {
                        $lignes[] = ['texte' => ($effet['nom'] ?? $heros).' perd le maximum gagné plus tôt (Corps '
                            .(int) ($effet['pv_body_max'] ?? 0).', Esprit '.(int) ($effet['pv_mind_max'] ?? 0).')', 'ton' => 'subit'];
                    }
                    break;
                case 'avancer_sur_chemin':
                    if (isset($effet['total'])) {
                        $lignes[] = ['texte' => ($effet['nom'] ?? $heros).' lance '.count((array) ($effet['faces'] ?? [])).' dé(s) : '.(int) $effet['total']
                            .(! empty($effet['avance']) ? ' — il avance de '.(int) ($effet['cases'] ?? 0).' cases sur le chemin' : ' — le chemin est barré, il reste là'), 'ton' => 'subit'];
                    }
                    break;
                case 'metamorphoser':
                    if ((array) ($effet['changes'] ?? []) !== []) {
                        $lignes[] = ['texte' => implode(', ', (array) $effet['changes']).' : changé(s) en '.($effet['en'] ?? 'monstre')
                            .' — ses dés, '.(int) ($effet['pv_body'] ?? 1).' point(s) de Corps au plus, aucun sort', 'ton' => 'subit'];
                    }
                    break;
                case 'rendre_forme':
                    if ((array) ($effet['rendus'] ?? []) !== []) {
                        $lignes[] = ['texte' => implode(', ', (array) $effet['rendus']).' : forme retrouvée, Corps au complet', 'ton' => 'succes'];
                    }
                    break;
                case 'franchir_portes':
                    if ((array) ($effet['passes'] ?? []) !== []) {
                        $lignes[] = ['texte' => implode(', ', (array) $effet['passes']).' : poussé(s) d\'un pas, à travers la porte', 'ton' => 'subit'];
                    }
                    break;
                case 'remplacer_objet':
                    foreach ((array) ($effet['remplaces'] ?? []) as $nom) {
                        $lignes[] = ['texte' => "{$nom} : {$effet['objet']} devient {$effet['par']}", 'ton' => 'subit'];
                    }
                    break;
                // Lot E2 (*Spirit Queen's Torment*, q. 8 B) : le soin d'une note.
                case 'soigner':
                    $parts = array_filter([(int) ($effet['body'] ?? 0) > 0 ? (int) $effet['body'].' point(s) de Corps' : null,
                        (int) ($effet['mind'] ?? 0) > 0 ? (int) $effet['mind'].' point(s) d\'Esprit' : null]);
                    $lignes[] = $parts !== []
                        ? ['texte' => ($effet['nom'] ?? $heros).' récupère '.implode(' et ', $parts), 'ton' => 'succes']
                        : ['texte' => ($effet['nom'] ?? $heros).' n\'a rien à récupérer', 'ton' => 'info'];
                    break;
                // Lot E2 (*Prophecy of Telor*, q. 2 A) : des figures gagnent la zone hors du plateau.
                case 'en_reserve':
                    if ((array) ($effet['monstres'] ?? []) !== []) {
                        $lignes[] = ['texte' => collect((array) $effet['monstres'])->countBy()->map(fn (int $n, string $nom) => "{$n} {$nom}")->implode(', ')
                            .' arrivent dans la zone hors du plateau ('.(int) ($effet['en_attente'] ?? 0).' y attendent)', 'ton' => 'subit'];
                    }
                    break;
                // Lot E2 (*Prophecy of Telor*, q. 7 à 11) : Melar lance un sort d'invocation.
                case 'invoquer':
                    $noms = collect((array) ($effet['invoques'] ?? []))->pluck('monstre');
                    $lignes[] = ['texte' => 'Sort de Dread : '.($effet['sort'] ?? 'une invocation').(isset($effet['de']) ? ' (dé : '.(int) $effet['de'].')' : '').' — '
                        .($noms->isEmpty() ? 'aucune place pour les figures, rien ne paraît' : 'surgissent : '.$noms->countBy()->map(fn (int $n, string $nom) => "{$n} {$nom}")->implode(', ')),
                        'ton' => $noms->isEmpty() ? 'info' : 'subit'];
                    break;
                // Lot E4 suite (*First Light* q. 7) : le meuble porté sur la case choisie, ou resté sur place (case prise).
                case 'deplacer_meuble':
                    $nomMeuble = (string) ($effet['nom'] ?? 'Le meuble');
                    if (! empty($effet['glisse'])) {
                        $lignes[] = ['texte' => "{$nomMeuble} est porté sur la case (".(int) ($effet['vers']['x'] ?? 0).', '.(int) ($effet['vers']['y'] ?? 0).')', 'ton' => 'info'];
                    } elseif (($effet['raison'] ?? null) !== 'detruit') {
                        $lignes[] = ['texte' => "{$nomMeuble} ne bouge pas : sa case d'arrivée n'est pas libre", 'ton' => 'info'];
                    }
                    break;
                // Lot E4 suite (*Dread Moon* q. 7 D) : la statue lance un sort de contrôle sur le héros qui entre — la même
                // ligne que le sort d'un piège (`JournalCombat`) : subi, résisté, ou subi puis libéré aussitôt.
                case 'lancer_sort_sur_heros':
                    $sortNom = (string) ($effet['sort'] ?? 'un sort de Dread');
                    $r = (array) ($effet['resultats'][0] ?? []);
                    if (! isset($r['cible'])) {
                        $lignes[] = ['texte' => "Sort de Dread : {$sortNom} — sans effet", 'ton' => 'info'];
                        break;
                    }
                    $rupture = is_array($r['rupture_immediate'] ?? null) ? $r['rupture_immediate'] : null;
                    $condition = (string) ($r['condition'] ?? $effet['condition'] ?? 'affecté');
                    $lignes[] = match (true) {
                        ! empty($r['effet_applique']) && empty($rupture['rompu']) => ['texte' => "{$heros} subit {$sortNom} — {$condition}", 'ton' => 'subit'],
                        ! empty($r['effet_applique']) => ['texte' => "{$heros} subit {$sortNom} ({$condition})… puis s'en libère aussitôt", 'ton' => 'pare'],
                        ! empty($r['garde_par_forge']) => ['texte' => "{$heros} — la garde absorbe {$sortNom}", 'ton' => 'pare'],
                        default => ['texte' => "{$heros} résiste à {$sortNom}", 'ton' => 'pare'],
                    };
                    break;
                case 'jouer_tour':
                    // Lot E4 : les figures désignées jouent MAINTENANT, avant les héros ; chacune s'annonce par son action.
                    $jouent = collect((array) ($effet['monstres'] ?? []));
                    $lignes[] = ['texte' => $jouent->isEmpty() ? 'Aucune figure ne joue' : 'Les figures jouent avant les héros : '.$jouent->implode(', '), 'ton' => 'info'];
                    break;
                case 'ouvrir_porte':
                    // Lot K5a : une porte déjà ouverte ne se raconte pas comme une ouverture. Lot E4, remarque 6 : elle le DIT.
                    if (! empty($effet['ouverte'])) {
                        $lignes[] = ['texte' => 'Une porte s\'ouvre d\'elle-même', 'ton' => 'info'];
                    } elseif (! empty($effet['deja'])) {
                        $lignes[] = ['texte' => ($effet['porte'] ?? null) === 'sortie'
                            ? 'La porte de sortie était déjà ouverte'
                            : 'La porte '.self::lieuDePorteDeNote($effet).' était déjà ouverte', 'ton' => 'info'];
                    }
                    break;
            }
        }

        return $lignes;
    }

    /** La porte d'une note, dite par sa case et son côté : « au nord de la case (3, 2) » (lot E4, remarque 6). */
    private static function lieuDePorteDeNote(array $effet): string
    {
        $cote = match ((string) ($effet['cote'] ?? '')) {
            'n' => 'au nord', 's' => 'au sud', 'e' => 'à l\'est', 'o' => 'à l\'ouest', default => null,
        };
        $case = $effet['case'] ?? null;

        if (! is_array($case)) {
            return 'de la note';
        }

        return $cote === null ? "en ({$case['x']}, {$case['y']})" : "{$cote} de la case ({$case['x']}, {$case['y']})";
    }

    private function voteResolu(array $a): array
    {
        return [[
            'texte' => (string) ($a['texte'] ?? 'Le vote est clos'),
            'ton' => ! empty($a['applique']) ? 'succes' : 'info',
        ]];
    }

    /**
     * *Sens du piège* : l'explorateur est AVERTI (le piège reste caché).
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function piegesPressentis(array $a, string $acteurNom): array
    {
        $pieges = array_values(array_filter((array) ($a['pieges_pressentis'] ?? []), 'is_array'));

        if ($pieges === []) {
            return [];
        }

        $cases = implode(' ; ', array_map(
            fn (array $p) => '('.(int) ($p['x'] ?? 0).', '.(int) ($p['y'] ?? 0).')',
            $pieges,
        ));

        return [$this->info(count($pieges) > 1
            ? "{$acteurNom} pressent ".count($pieges)." pièges cachés tout près — {$cases} (Sens du piège ; ils restent cachés)"
            : "{$acteurNom} pressent un piège caché tout près — {$cases} (Sens du piège ; il reste caché)")];
    }

    /**
     * LA SALLE DANGEREUSE (2026-10-23) : une forge ou une fournaise qui brûle le héros qui finit son déplacement ou son
     * tour dans sa salle. Dit QUAND (la fin du déplacement, la fin du tour), QUEL meuble, et le dé — un coup muet se
     * prendrait pour une erreur. La phrase n'emploie aucun article devant le nom du meuble (« — Forge des nains : … »).
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function salleDangereuse(array $a): array
    {
        $cible = (string) ($a['personnage']['nom'] ?? 'Un héros');
        $meuble = (string) ($a['mobilier']['nom'] ?? 'une source de chaleur');
        $degats = (int) ($a['degats'] ?? 0);
        $de = (int) ($a['touches'] ?? 0) > 0 ? 'le dé montre un crâne' : 'le dé ne montre aucun crâne';

        $geste = ($a['moment'] ?? null) === 'fin_deplacement'
            ? "{$cible} termine son déplacement dans une salle chauffée"
            : "{$cible} termine son tour dans une salle chauffée";

        // FIOLE D'ONGUENT (lot E2) : les points absorbés se disent.
        $onguent = (int) ($a['absorbes'] ?? 0) > 0 ? ' ; l\'onguent absorbe '.(int) $a['absorbes'].' point(s)' : '';

        if ($degats <= 0) {
            return [['texte' => "{$geste} — {$meuble} : rien, {$de}{$onguent}", 'ton' => 'pare']];
        }

        $lignes = [['texte' => "{$geste} — {$meuble} : −{$degats} PV de Body ({$de}){$onguent}", 'ton' => 'subit']];

        if (! empty($a['tombe'])) {
            $lignes[] = ['texte' => "{$cible} s'effondre !", 'ton' => 'chute'];
        }

        return $lignes;
    }

    /**
     * LE DÉSAMORÇAGE D'UNE FOURNAISE (2026-10-23) : le même verbe que le piège (« désamorcer »), avec le jet de sa
     * procédure réelle. Réussi, la chaleur tombe ; raté, elle reste — et le fil dit pourquoi.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function desamorcageMobilier(array $a, string $acteurNom): array
    {
        $meuble = (string) ($a['mobilier']['nom'] ?? 'une source de chaleur');
        $methode = ($a['methode'] ?? null) === 'sans_outils' ? '1 dé de combat' : 'jet de Body';

        if (! empty($a['succes'])) {
            return [['texte' => "{$acteurNom} désamorce une source de chaleur ({$meuble}) — {$methode}, réussi", 'ton' => 'succes']];
        }

        return [['texte' => "{$acteurNom} rate le désamorçage ({$meuble}) — {$methode}, la chaleur reste", 'ton' => 'echec']];
    }

    /**
     * LA PORTE À CONDITION (2026-10-23) : deux dés rouges contre la valeur du verrou (le Corps de départ, ou l'Esprit actuel).
     * Dit le total, la condition, et — quand le jet rate — que le tour s'achève : « their turn ends » (les deux textes).
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function porteCondition(array $a, string $acteurNom): array
    {
        $faces = array_map('intval', (array) ($a['faces'] ?? []));
        $des = count($faces) === 1 ? '1 dé rouge' : count($faces).' dés rouges';
        $total = (int) ($a['total'] ?? array_sum($faces));
        $verrou = (string) ($a['verrou'] ?? 'porte');
        $valeur = (int) ($a['valeur'] ?? 0);
        $condition = ($a['comparaison'] ?? null) === 'strict' ? "moins que {$valeur}" : "au plus {$valeur}";

        if (! empty($a['reussi'])) {
            return [['texte' => "{$acteurNom} ouvre la {$verrou} : {$des} font {$total}, {$condition} — elle s'ouvre", 'ton' => 'succes']];
        }

        return [['texte' => "{$acteurNom} échoue devant la {$verrou} : {$des} font {$total}, il fallait {$condition} — le tour s'achève", 'ton' => 'echec']];
    }

    /**
     * LE TIRAGE DU MÉTAMORPHE (2026-10-23) : à chaque mort, la carte tirée au hasard. Une carte qui égale celle qui vient de
     * tomber, c'est la mort pour de bon ; une autre, c'est sa nouvelle forme (la ligne de changement de forme la dit ensuite).
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function metamorpheTirage(array $a): array
    {
        $nom = (string) ($a['monstre'] ?? 'Le métamorphe');
        $carte = (string) ($a['carte'] ?? '');

        if (! empty($a['definitif'])) {
            return [['texte' => "{$nom} reprend la forme de {$carte} : il meurt pour de bon", 'ton' => 'mort']];
        }

        return [['texte' => "{$nom} : la carte tirée est {$a['tire']}, il prend sa forme", 'ton' => 'info']];
    }
}
