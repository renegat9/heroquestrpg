<?php

declare(strict_types=1);

use App\Engine\Des\LanceurDes;
use App\Engine\Des\LanceurDeterministe;
use App\Jobs\GenererMenu;
use App\Models\Groupe;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Classique\CoffresPieges;
use App\Partie\Classique\PassagesDUnPas;
use App\Partie\Classique\PorteurObjet;
use App\Partie\Classique\TableDuSorcier;
use App\Partie\Classique\ValidationCampagne;
use App\Partie\MenuMoteur;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\SortDreadSeeder;
use Database\Seeders\SortSeeder;
use Database\Seeders\TerrainSeeder;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Classique\DocumentExemple;

/*
 * LE LOT E4 (2026-11-28) — les miroirs, le Charme lunaire et le lunarium, la table du sorcier, le départ dans une salle, la fin
 * « passages ». Plateau inventé (`DocumentExemple`) ; les règles citées viennent des livrets, hors dépôt :
 *   - Dread Moon q. 6 D (la momie tombe en poussière), q. 7 C (le coffre au sceau lunaire), q. 7 G (le miroir, le Charme), q. 9 C
 *     (l'établi, le lunarium, « when all heroes have passed through the Mirror Gates »), q. 10 (départ dans la salle des miroirs),
 *     p. 3 (la table du sorcier) ;
 *   - Mage of the Mirror q. 9 B (le miroir noirci par le porteur du lunarium, qui ouvre le passage à tous, sens unique).
 * Chaque mécanique se joue par les vraies routes (menu, choix) : rien n'est appelé à la main, sauf l'état des héros posé par le test.
 */
beforeEach(function () {
    $this->seed([ClasseHerosSeeder::class, MobilierSeeder::class, MonstreSeeder::class, PiegeSeeder::class, TerrainSeeder::class,
        ObjetSeeder::class, SortSeeder::class, SortDreadSeeder::class]);
});

/** La campagne d'essai, une quête : aucun monstre, piège, terrain, meuble ni bloc de l'exemple ; fin « sortir » par défaut. */
function campagneE4(array $quete = []): array
{
    $campagne = DocumentExemple::campagne();
    $campagne['prerequis_heros'] = [];
    $campagne['quetes'][0] = array_replace($campagne['quetes'][0], [
        'monstres' => [], 'pieges' => [], 'terrain' => [], 'mobilier' => [], 'blocs' => [],
        'fin' => ['type' => 'sortir', 'libelle' => 'Ressortir.'],
    ], $quete);

    return $campagne;
}

/**
 * Une note qui REMPLACE la carte de trésor de la salle (un or fixe) : la fouille ne tire rien au hasard, et l'effet testé est seul.
 * Une table du sorcier s'ajoute à la fouille, note ou carte : c'est ce que le test vérifie.
 */
function notePiocheE4(string $salle): array
{
    return ['repere' => 'T', 'quand' => ['declencheur' => 'fouille_tresor', 'cible' => ['salle' => $salle]], 'alors' => [['effet' => 'or', 'or' => 10]]];
}

/** La quête complète de ce lot : chaque clé nouvelle y figure, une fois. Elle doit passer la validation sans refus. */
function questeCompleteE4(): array
{
    return campagneE4([
        'monstres' => [['slug' => 'squelette', 'x' => 10, 'y' => 5]],
        'mobilier' => [['slug' => 'etabli-dalchimiste', 'x' => 2, 'y' => 2, 'rotation' => 0], ['slug' => 'table-du-sorcier', 'x' => 8, 'y' => 2, 'rotation' => 0]],
        'depart' => ['type' => 'salle', 'x' => 2, 'y' => 4],
        'fin' => ['type' => 'passages', 'passage' => 0, 'libelle' => 'Passer le miroir.'],
        'regles' => [
            'tables_du_sorcier' => true,
            'passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'miroir' => true, 'sens_unique' => true, 'si_porte' => 'charme-lunaire']],
        ],
        'coffres_pieges' => [['salle' => 'galerie', 'degats' => 2, 'sauf_porte' => 'charme-lunaire', 'introuvable' => true, 'indesarmable' => true]],
        'notes' => [
            ['repere' => 'A', 'quand' => ['declencheur' => 'entree', 'cible' => ['case' => ['x' => 9, 'y' => 4]], 'si_porte' => 'charme-lunaire'],
                'alors' => [['effet' => 'tomber', 'monstres' => [0]]]],
            ['repere' => 'B', 'quand' => ['declencheur' => 'entree', 'cible' => ['cases' => [['x' => 5, 'y' => 5]]], 'si_porte' => 'lunarium'],
                'alors' => [['effet' => 'drapeau', 'nom' => 'miroir_noir']]],
            ['repere' => 'C', 'quand' => ['declencheur' => 'entree', 'cible' => ['case' => ['x' => 3, 'y' => 4]], 'sauf_porte' => 'charme-lunaire'],
                'alors' => [['effet' => 'degats', 'body' => 1]]],
        ],
        'gestes' => [['libelle' => 'Transformer le Charme en lunarium', 'salle' => 'entree', 'pres_du_meuble' => 0, 'si_porte' => 'charme-lunaire',
            'alors' => [['effet' => 'remplacer_objet', 'slug' => 'charme-lunaire', 'par' => 'lunarium', 'du_heros' => true]]]],
    ]);
}

/** @return list<string> les codes de refus de la validation */
function codesE4(array $campagne): array
{
    return array_column(app(ValidationCampagne::class)->valider($campagne), 'code');
}

/**
 * Crée un héros (son compte d'abord : `connecterJoueur()` ouvre la session du compte) et lui donne les objets nommés.
 *
 * @param  list<string>  $objets  slugs du catalogue, dans le sac
 */
function herosE4(string $pseudo, string $nom, string $classe = 'barbare', array $objets = []): Personnage
{
    $compte = connecterJoueur($pseudo);
    $heros = Personnage::create([
        'joueur_id' => $compte->id, 'nom' => $nom, 'classe' => $classe, 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 30, 'pv_body' => 30, 'pv_mind_max' => 4, 'pv_mind' => 4,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
    foreach ($objets as $slug) {
        $objet = \App\Models\Objet::where('nom', ucfirst(str_replace('-', ' ', $slug)))->first()
            ?? \App\Models\Objet::all()->first(fn ($o) => \App\Partie\Classique\CatalogueConstructeur::slug($o->nom) === $slug);
        $heros->inventaire()->create(['objet_id' => $objet->id, 'emplacement' => 'sac', 'quantite' => 1]);
    }

    return $heros;
}

/**
 * Un groupe classique, la quête 1 ouverte. Chaque spec : `[pseudo, nom, classe, objets]`. Le premier fonde le groupe et a la main.
 *
 * @param  list<array{0: string, 1: string, 2: string, 3?: list<string>}>  $specs
 * @return array{code: string, groupe: Groupe, quete: Quete, heros: Personnage, membres: list<Personnage>}
 */
function partieE4(object $test, array $campagne, array $specs): array
{
    app(CampagnesConstruites::class)->enregistrer($campagne);
    $membres = [];
    foreach ($specs as $spec) {
        $membres[] = herosE4($spec[0], $spec[1], $spec[2], $spec[3] ?? []);
        if (count($membres) === 1) {
            $code = $test->postJson('/api/classique', ['nom' => 'Les Essayeurs', 'campagne' => 'campagne-d-essai', 'personnage_id' => $membres[0]->id])
                ->assertCreated()->json('groupe.identifiant');
        } else {
            $test->postJson("/api/groupes/{$code}/joueurs", ['personnage_id' => $membres[array_key_last($membres)]->id])->assertSuccessful();
        }
    }
    $test->actingAs(\App\Auth\JoueurAuthentifiable::find($membres[0]->joueur_id), 'joueur');
    $groupe = Groupe::where('identifiant', $code)->firstOrFail();
    $test->postJson("/api/groupes/{$code}/quetes")->assertCreated();

    return ['code' => $code, 'groupe' => $groupe, 'quete' => Quete::findOrFail($groupe->refresh()->quete_courante_id), 'heros' => $membres[0], 'membres' => $membres];
}

/** Le joueur qui a la main devient ce héros (la route de choix lit le compte connecté). */
function agirE4(object $test, Personnage $heros): void
{
    $test->actingAs(\App\Auth\JoueurAuthentifiable::find($heros->joueur_id), 'joueur');
}

/** Pose un héros à une case, avec du mouvement : l'état de départ de la quête, pour le test seulement. */
function placerE4(array $partie, Personnage $heros, int $x, int $y, int $pas = 5): void
{
    $partie['quete']->etatsPersonnages()->where('personnage_id', $heros->id)->update([
        'position_x' => $x, 'position_y' => $y, 'a_deplace' => false, 'deplacement_restant' => $pas,
    ]);
}

/** Les identifiants des options que le menu offre à ce héros. @return list<string> */
function menuE4(array $partie, Personnage $heros): array
{
    return collect(app(MenuMoteur::class)->generer($partie['groupe']->fresh(), $heros->fresh())['options'])->pluck('id')->all();
}

function choixE4(object $test, array $partie, string $option, array $parametres = []): \Illuminate\Testing\TestResponse
{
    // Le menu se met en cache PAR héros : on le relit pour celui qui a la main, quel qu'il soit.
    foreach ($partie['membres'] as $membre) {
        Cache::forget(GenererMenu::cleDuHeros($partie['groupe'], $membre));
    }
    $test->getJson("/api/groupes/{$partie['code']}/menu")->assertOk();

    return $test->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => $option, 'parametres' => $parametres]);
}

/** Le héros qui a la main se déplace jusqu'à (x, y) par la vraie route, dés de déplacement imposés (6). */
function deplacerE4(object $test, array $partie, int $x, int $y): \Illuminate\Testing\TestResponse
{
    app()->instance(LanceurDes::class, new LanceurDeterministe(array_fill(0, 40, 6)));

    return choixE4($test, $partie, 'se_deplacer', ['x' => $x, 'y' => $y]);
}

function pvE4(Personnage $heros): array
{
    $heros = $heros->fresh();

    return [(int) $heros->pv_body, (int) $heros->pv_mind];
}

// ---------------------------------------------------------------- 1. La validation : chaque refus nomme ce qui cloche

it('la quête complète de ce lot passe la validation sans un refus', function () {
    expect(codesE4(questeCompleteE4()))->toBe([]);
});

it('refuse chaque nouvelle clé mal écrite, en la nommant (catalogue inconnu, index absent, type, couple contradictoire)', function (array $changement, string $code) {
    $campagne = questeCompleteE4();
    $campagne = array_replace_recursive($campagne, $changement);
    expect(codesE4($campagne))->toContain($code);
})->with([
    'sauf_porte : un objet inconnu' => [['quetes' => [0 => ['notes' => [2 => ['quand' => ['sauf_porte' => 'bidule']]]]]], 'catalogue_inconnu'],
    'si_porte et sauf_porte sur le même objet' => [['quetes' => [0 => ['notes' => [2 => ['quand' => ['si_porte' => 'charme-lunaire', 'sauf_porte' => 'charme-lunaire']]]]]], 'valeur_invalide'],
    'tomber : une figure absente de la quête' => [['quetes' => [0 => ['notes' => [0 => ['alors' => [['effet' => 'tomber', 'monstres' => [5]]]]]]]], 'cible_inconnue'],
    'fin passages : le passage désigné n\'existe pas' => [['quetes' => [0 => ['fin' => ['passage' => 3]]]], 'cible_inconnue'],
    'passages : sens_unique n\'est pas un booléen' => [['quetes' => [0 => ['regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'sens_unique' => 'oui']]]]]], 'type_invalide'],
    'passages : porte un objet inconnu' => [['quetes' => [0 => ['regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'si_porte' => 'bidule']]]]]], 'catalogue_inconnu'],
    'passages : les deux bouts sont la même case' => [['quetes' => [0 => ['regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 6, 'y' => 5]]]]]]], 'valeur_invalide'],
    'départ dans une salle, hors d\'une salle ouverte' => [['quetes' => [0 => ['depart' => ['type' => 'salle', 'x' => 12, 'y' => 12]]]], 'depart_invalide'],
    'fin « sortir » sans sortie, avec un départ dans une salle' => [['quetes' => [0 => ['depart' => ['type' => 'salle', 'x' => 2, 'y' => 4], 'fin' => ['type' => 'sortir', 'libelle' => 'Sortir.']]]], 'valeur_invalide'],
    'coffre : un objet inconnu' => [['quetes' => [0 => ['coffres_pieges' => [['salle' => 'galerie', 'degats' => 2, 'sauf_porte' => 'bidule']]]]], 'catalogue_inconnu'],
    'coffre : introuvable n\'est pas un booléen' => [['quetes' => [0 => ['coffres_pieges' => [['salle' => 'galerie', 'degats' => 2, 'introuvable' => 'oui']]]]], 'type_invalide'],
    'règle : tables_du_sorcier n\'est pas un booléen' => [['quetes' => [0 => ['regles' => ['tables_du_sorcier' => 'oui']]]], 'type_invalide'],
    'remplacer : du_heros n\'est pas un booléen' => [['quetes' => [0 => ['notes' => [0 => ['alors' => [['effet' => 'remplacer_objet', 'slug' => 'charme-lunaire', 'par' => 'lunarium', 'du_heros' => 'oui']]]]]]], 'type_invalide'],
]);

// ---------------------------------------------------------------- 2. Le Charme lunaire : la condition négative et la chute (Dread Moon q. 6 D, q. 7 C)

it('q. 6 D : la momie tombe en poussière quand un porteur du Charme entre — sans frappe, et la note « mort » la voit', function () {
    $campagne = campagneE4([
        'monstres' => [['slug' => 'squelette', 'x' => 10, 'y' => 5]],
        'notes' => [
            ['repere' => 'A', 'quand' => ['declencheur' => 'entree', 'cible' => ['case' => ['x' => 9, 'y' => 4]], 'si_porte' => 'charme-lunaire'],
                'alors' => [['effet' => 'tomber', 'monstres' => [0]]]],
            ['repere' => 'M', 'quand' => ['declencheur' => 'mort', 'cible' => ['monstre' => 0]], 'alors' => [['effet' => 'drapeau', 'nom' => 'momie_tombee']]],
        ],
    ]);
    expect(codesE4($campagne))->toBe([]);
    $partie = partieE4($this, $campagne, [['alice', 'Albrecht', 'barbare'], ['bob', 'Brunhild', 'barbare', ['charme-lunaire']]]);
    [$sans, $avec] = $partie['membres'];
    $quete = $partie['quete'];

    // Sans Charme : la case est franchie, rien ne tombe.
    placerE4($partie, $sans, 8, 4);
    agirE4($this, $sans);
    deplacerE4($this, $partie, 9, 4)->assertAccepted();
    expect($quete->fresh()->instancesMonstres()->first()->etat)->toBe('actif')
        ->and($quete->fresh()->aDrapeau('momie_tombee'))->toBeFalse();

    // Le premier héros rend la main hors de la case ; le porteur du Charme entre à son tour.
    choixE4($this, $partie, 'attendre')->assertAccepted();
    placerE4($partie, $sans, 2, 4);
    placerE4($partie, $avec, 8, 4);
    agirE4($this, $avec);
    deplacerE4($this, $partie, 9, 4)->assertAccepted();
    $figure = $quete->fresh()->instancesMonstres()->first();
    expect($figure->etat)->toBe('vaincu')
        ->and((int) $figure->pv_body)->toBe(0)
        ->and($quete->fresh()->aDrapeau('momie_tombee'))->toBeTrue();
});

it('q. 7 C : le coffre au sceau lunaire frappe 2 PV qui ouvre sans Charme — le porteur l\'ouvre sans risque, et le piège est désamorcé', function () {
    $campagne = campagneE4([
        'coffres_pieges' => [['salle' => 'entree', 'degats' => 2, 'sauf_porte' => 'charme-lunaire', 'introuvable' => true, 'indesarmable' => true]],
        'notes' => [notePiocheE4('entree')],
    ]);
    expect(codesE4($campagne))->toBe([]);

    // Sans Charme : fouiller le trésor déclenche le piège, 2 PV.
    $partie = partieE4($this, $campagne, [['alice', 'Albrecht', 'barbare']]);
    choixE4($this, $partie, 'fouiller_tresor')->assertStatus(202);
    expect(pvE4($partie['heros']))->toBe([28, 4]);

    // Avec le Charme : rien ne frappe, et le coffre n'est plus piégé.
    $partie2 = partieE4($this, $campagne, [['bob', 'Brunhild', 'barbare', ['charme-lunaire']]]);
    choixE4($this, $partie2, 'fouiller_tresor')->assertStatus(202);
    expect(pvE4($partie2['heros']))->toBe([30, 4])
        ->and(app(CoffresPieges::class)->actif($partie2['quete']->fresh(), 0))->toBeNull()
        ->and(data_get($partie2['quete']->fresh()->drapeaux, CoffresPieges::DRAPEAU.'.entree'))->toBe(CoffresPieges::DESAMORCE);
});

it('q. 7 C : « ni détectable ni désarmable » — un coffre introuvable ne se trouve jamais, un coffre indésarmable ne s\'offre pas au désamorçage', function () {
    $introuvable = partieE4($this, campagneE4(['coffres_pieges' => [['salle' => 'entree', 'degats' => 2, 'introuvable' => true]]]), [['alice', 'Albrecht', 'barbare']]);
    expect(app(CoffresPieges::class)->decouvrir($introuvable['quete']->fresh(), 0))->toBeNull();

    $indesarmable = partieE4($this, campagneE4(['coffres_pieges' => [['salle' => 'entree', 'degats' => 2, 'indesarmable' => true]]]), [['bob', 'Brunhild', 'barbare']]);
    $coffres = app(CoffresPieges::class);
    expect($coffres->decouvrir($indesarmable['quete']->fresh(), 0))->not->toBeNull();
    expect($coffres->aDesamorcer($indesarmable['quete']->fresh(), 0))->toBeNull();
});

it('une note « sauf s\'il porte » joue pour qui ne porte pas l\'objet — et pas pour celui qui le porte', function () {
    $campagne = campagneE4(['notes' => [
        ['repere' => 'C', 'quand' => ['declencheur' => 'entree', 'cible' => ['case' => ['x' => 3, 'y' => 4]], 'sauf_porte' => 'charme-lunaire'],
            'alors' => [['effet' => 'degats', 'body' => 1]]],
    ]]);
    expect(codesE4($campagne))->toBe([]);
    $partie = partieE4($this, $campagne, [['alice', 'Albrecht', 'barbare'], ['bob', 'Brunhild', 'barbare', ['charme-lunaire']]]);
    $albrecht = $partie['membres'][0];
    $brunhild = $partie['membres'][1];

    placerE4($partie, $brunhild, 6, 2);
    placerE4($partie, $albrecht, 2, 4);
    agirE4($this, $albrecht);
    deplacerE4($this, $partie, 3, 4)->assertAccepted();
    expect(pvE4($albrecht))->toBe([29, 4]);

    // Le tour passe à Brunhild, qui n'a pas de Charme : elle, rien.
    choixE4($this, $partie, 'attendre')->assertAccepted();
    placerE4($partie, $albrecht, 5, 2);
    placerE4($partie, $brunhild, 2, 4);
    agirE4($this, $brunhild);
    deplacerE4($this, $partie, 3, 4)->assertAccepted();
    expect(pvE4($brunhild))->toBe([30, 4]);
});

// ---------------------------------------------------------------- 3. Le lunarium : l'établi transforme UN Charme (Dread Moon q. 9 C)

it('q. 9 C : à l\'établi, le geste transforme le Charme du SEUL héros qui agit — les autres porteurs gardent le leur', function () {
    $campagne = campagneE4([
        'mobilier' => [['slug' => 'etabli-dalchimiste', 'x' => 2, 'y' => 2, 'rotation' => 0]],
        'gestes' => [['libelle' => 'Transformer le Charme en lunarium', 'salle' => 'entree', 'pres_du_meuble' => 0, 'si_porte' => 'charme-lunaire',
            'alors' => [['effet' => 'remplacer_objet', 'slug' => 'charme-lunaire', 'par' => 'lunarium', 'du_heros' => true]]]],
    ]);
    expect(codesE4($campagne))->toBe([]);
    $partie = partieE4($this, $campagne, [
        ['alice', 'Albrecht', 'barbare', ['charme-lunaire', 'charme-lunaire']],
        ['bob', 'Brunhild', 'barbare', ['charme-lunaire']],
        ['carl', 'Carl', 'barbare', []],
    ]);
    [$albrecht, $brunhild, $carl] = $partie['membres'];
    placerE4($partie, $albrecht, 2, 4);
    placerE4($partie, $brunhild, 3, 4);
    placerE4($partie, $carl, 5, 3);

    // Qui porte un Charme peut faire le geste, qui n'en porte pas ne le voit pas.
    expect(menuE4($partie, $albrecht))->toContain('geste_0')
        ->and(menuE4($partie, $carl))->not->toContain('geste_0');

    agirE4($this, $albrecht);
    choixE4($this, $partie, 'geste_0')->assertStatus(202);

    // Albrecht ne perd qu'UN des deux Charmes ; Brunhild garde le sien.
    expect(PorteurObjet::porte($albrecht->fresh(), 'lunarium'))->toBeTrue()
        ->and($albrecht->fresh()->inventaire()->whereHas('objet', fn ($q) => $q->where('nom', 'Charme lunaire'))->count())->toBe(1)
        ->and(PorteurObjet::porte($brunhild->fresh(), 'charme-lunaire'))->toBeTrue()
        ->and(PorteurObjet::porte($brunhild->fresh(), 'lunarium'))->toBeFalse();
});

// ---------------------------------------------------------------- 4. Le miroir : passage conditionné, sens unique, activation (MM q. 9 B ; DM q. 7 G)

it('q. 7 G : le miroir ne se traverse qu\'avec l\'objet nommé ; le menu l\'offre comme « Traverser le miroir »', function () {
    $campagne = campagneE4(['regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'miroir' => true, 'si_porte' => 'charme-lunaire']]]]);
    expect(codesE4($campagne))->toBe([]);
    // Le porteur agit en premier (l'ordre du tour : seul le héros qui a la main reçoit un menu).
    $partie = partieE4($this, $campagne, [['bob', 'Brunhild', 'barbare', ['charme-lunaire']], ['alice', 'Albrecht', 'barbare']]);
    [$avec, $sans] = $partie['membres'];

    placerE4($partie, $sans, 6, 5);
    expect(menuE4($partie, $sans))->not->toContain('passage_0');

    placerE4($partie, $avec, 6, 5);
    $option = collect(app(MenuMoteur::class)->generer($partie['groupe']->fresh(), $avec->fresh())['options'])->firstWhere('id', 'passage_0');
    expect($option['libelle'] ?? null)->toStartWith('Traverser le miroir');

    agirE4($this, $avec);
    choixE4($this, $partie, 'passage_0')->assertAccepted();
    $etat = $partie['quete']->fresh()->etatsPersonnages()->where('personnage_id', $avec->id)->first();
    expect([(int) $etat->position_x, (int) $etat->position_y])->toBe([7, 5])
        ->and((int) $etat->deplacement_restant)->toBe(4);
});

it('un miroir à sens unique ne se retraverse pas : de l\'autre côté, le menu ne l\'offre plus', function () {
    $campagne = campagneE4(['regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'miroir' => true, 'sens_unique' => true, 'si_porte' => 'charme-lunaire']]]]);
    $partie = partieE4($this, $campagne, [['bob', 'Brunhild', 'barbare', ['charme-lunaire']]]);
    $brunhild = $partie['heros'];

    placerE4($partie, $brunhild, 7, 5);
    expect(menuE4($partie, $brunhild))->not->toContain('passage_0');

    placerE4($partie, $brunhild, 6, 5);
    expect(menuE4($partie, $brunhild))->toContain('passage_0');
});

it('MM q. 9 B : un porteur du lunarium qui s\'approche noircit le miroir — ensuite, TOUT héros passe (sens unique)', function () {
    $campagne = campagneE4([
        'notes' => [['repere' => 'B', 'quand' => ['declencheur' => 'entree', 'cible' => ['cases' => [['x' => 5, 'y' => 5]]], 'si_porte' => 'lunarium'],
            'alors' => [['effet' => 'drapeau', 'nom' => 'miroir_noir']]]],
        'regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'miroir' => true, 'sens_unique' => true, 'si_drapeau' => 'miroir_noir']]],
    ]);
    expect(codesE4($campagne))->toBe([]);
    $partie = partieE4($this, $campagne, [['bob', 'Brunhild', 'barbare', ['lunarium']], ['alice', 'Albrecht', 'barbare']]);
    [$porteur, $sans] = $partie['membres'];

    // Le miroir est clair : personne ne passe.
    placerE4($partie, $sans, 6, 5);
    expect(menuE4($partie, $sans))->not->toContain('passage_0');

    // Le porteur s'approche : la note joue, le miroir se noircit.
    placerE4($partie, $porteur, 4, 5);
    agirE4($this, $porteur);
    deplacerE4($this, $partie, 5, 5)->assertAccepted();
    expect($partie['quete']->fresh()->aDrapeau('miroir_noir'))->toBeTrue();

    // Désormais, celui qui n'a rien le traverse.
    placerE4($partie, $sans, 6, 5);
    expect(menuE4($partie, $sans))->toContain('passage_0');
});

it('publie les bouts des miroirs (case, sens unique, objet exigé) pour que la table les dessine', function () {
    $campagne = campagneE4(['regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'miroir' => true, 'sens_unique' => true, 'si_porte' => 'charme-lunaire']]]]);
    $partie = partieE4($this, $campagne, [['bob', 'Brunhild', 'barbare']]);
    expect(PassagesDUnPas::miroirs($partie['quete']->fresh()))->toBe([
        ['x' => 6, 'y' => 5, 'sens_unique' => true, 'exige' => 'Charme lunaire'],
        ['x' => 7, 'y' => 5, 'sens_unique' => true, 'exige' => 'Charme lunaire'],
    ]);
    // Une fois la quête lue par l'écran, les bouts visibles sont publiés (hors brouillard).
    $etat = $this->getJson("/api/groupes/{$partie['code']}/etat")->assertOk()->json();
    expect(collect(data_get($etat, 'carte.miroirs', []))->pluck('x')->all())->toContain(6);
});

// ---------------------------------------------------------------- 5. La fin « passages » : le dernier franchissement clôt la quête (DM q. 9 C)

it('q. 9 C : la quête se termine au franchissement du dernier héros debout — sans marche vers l\'escalier', function () {
    $campagne = campagneE4([
        'monstres' => [['slug' => 'squelette', 'x' => 10, 'y' => 5]],
        'fin' => ['type' => 'passages', 'passage' => 0, 'libelle' => 'Passer le miroir.'],
        'regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'miroir' => true, 'si_porte' => 'charme-lunaire']]],
    ]);
    expect(codesE4($campagne))->toBe([]);
    $partie = partieE4($this, $campagne, [['alice', 'Albrecht', 'barbare', ['charme-lunaire']], ['bob', 'Brunhild', 'barbare', ['charme-lunaire']]]);
    [$albrecht, $brunhild] = $partie['membres'];
    $quete = $partie['quete'];

    // Albrecht passe : Brunhild n'est pas encore passée, la quête continue.
    placerE4($partie, $albrecht, 6, 5);
    agirE4($this, $albrecht);
    choixE4($this, $partie, 'passage_0')->assertAccepted();
    expect($quete->fresh()->etat)->not->toBe('terminee');

    // Albrecht termine son tour, hors de la case d'arrivée ; Brunhild passe à son tour : la quête est gagnée, à l'instant.
    choixE4($this, $partie, 'attendre')->assertAccepted();
    placerE4($partie, $albrecht, 2, 2);
    placerE4($partie, $brunhild, 6, 5);
    agirE4($this, $brunhild);
    choixE4($this, $partie, 'passage_0')->assertAccepted();
    expect($quete->fresh()->etat)->toBe('terminee');
});

it('la fin « passages » compte chaque héros DEBOUT : un héros tombé ne bloque pas, et une quête sans franchissement n\'est jamais gagnée', function () {
    $partie = partieE4($this, campagneE4([
        'fin' => ['type' => 'passages', 'passage' => 0, 'libelle' => 'Passer le miroir.'],
        'regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'miroir' => true]]],
        'monstres' => [['slug' => 'squelette', 'x' => 10, 'y' => 5]],
    ]), [['alice', 'Albrecht', 'barbare'], ['bob', 'Brunhild', 'barbare']]);
    [$albrecht, $brunhild] = $partie['membres'];
    $quete = $partie['quete']->fresh();

    expect($quete->objectifAccompli())->toBeFalse();
    $quete->noterFranchissement(0, $albrecht->id);
    expect($quete->fresh()->objectifAccompli())->toBeFalse();

    $quete->etatsPersonnages()->where('personnage_id', $brunhild->id)->update(['tombe' => true]);
    expect($quete->fresh()->objectifAccompli())->toBeTrue();
});

// ---------------------------------------------------------------- 6. Le départ dans une salle, sans escalier (DM q. 10)

it('q. 10 : le départ dans une salle — les héros commencent dans la salle désignée, sans escalier ni porte', function () {
    $campagne = campagneE4([
        'monstres' => [['slug' => 'squelette', 'x' => 10, 'y' => 5]],
        'depart' => ['type' => 'salle', 'x' => 7, 'y' => 3],
        'fin' => ['type' => 'vaincre', 'cibles' => [0], 'libelle' => 'Vaincre le squelette.'],
    ]);
    expect(codesE4($campagne))->toBe([]);
    $partie = partieE4($this, $campagne, [['alice', 'Albrecht', 'barbare']]);
    $quete = $partie['quete']->fresh();

    expect([(int) $quete->etatsPersonnages()->first()->position_x, (int) $quete->etatsPersonnages()->first()->position_y])->toBe([7, 3])
        ->and($quete->acces['entree']['type'])->toBe('salle')
        ->and($quete->carte->grille['escalier'] ?? null)->toBeNull();
});

// ---------------------------------------------------------------- 7. La table du sorcier (Dread Moon p. 3)

it('p. 3 : la table du sorcier — l\'elfe qui fouille la salle regagne 1 PV et 1 PM ; le barbare sans Charme ne regagne rien', function () {
    $campagne = campagneE4([
        'mobilier' => [['slug' => 'table-du-sorcier', 'x' => 8, 'y' => 2, 'rotation' => 0]],
        'regles' => ['tables_du_sorcier' => true],
        'notes' => [notePiocheE4('galerie')],
    ]);
    expect(codesE4($campagne))->toBe([]);

    $elfe = partieE4($this, $campagne, [['alice', 'Ilmarë', 'elfe']]);
    $quete = $elfe['quete'];
    $quete->update(['salles_decouvertes' => [0, 1]]);
    placerE4($elfe, $elfe['heros'], 9, 4);
    $elfe['heros']->update(['pv_body' => 29, 'pv_mind' => 3]);
    choixE4($this, $elfe, 'fouiller_tresor')->assertStatus(202);
    expect(pvE4($elfe['heros']))->toBe([30, 4]);

    $barbare = partieE4($this, $campagne, [['bob', 'Brunhild', 'barbare']]);
    $barbare['quete']->update(['salles_decouvertes' => [0, 1]]);
    placerE4($barbare, $barbare['heros'], 9, 4);
    $barbare['heros']->update(['pv_body' => 29, 'pv_mind' => 3]);
    choixE4($this, $barbare, 'fouiller_tresor')->assertStatus(202);
    expect(pvE4($barbare['heros']))->toBe([29, 3]);

    // Le porteur du Charme lunaire, même barbare, en profite.
    $porteur = partieE4($this, $campagne, [['carl', 'Carl', 'barbare', ['charme-lunaire']]]);
    $porteur['quete']->update(['salles_decouvertes' => [0, 1]]);
    placerE4($porteur, $porteur['heros'], 9, 4);
    $porteur['heros']->update(['pv_body' => 29, 'pv_mind' => 3]);
    choixE4($this, $porteur, 'fouiller_tresor')->assertStatus(202);
    expect(pvE4($porteur['heros']))->toBe([30, 4]);
});

it('la table du sorcier ne soigne qu\'avec sa règle : sans elle, même un elfe ne regagne rien', function () {
    $campagne = campagneE4(['mobilier' => [['slug' => 'table-du-sorcier', 'x' => 8, 'y' => 2, 'rotation' => 0]], 'notes' => [notePiocheE4('galerie')]]);
    expect(codesE4($campagne))->toBe([]);
    $elfe = partieE4($this, $campagne, [['alice', 'Ilmarë', 'elfe']]);
    $elfe['quete']->update(['salles_decouvertes' => [0, 1]]);
    placerE4($elfe, $elfe['heros'], 9, 4);
    $elfe['heros']->update(['pv_body' => 29, 'pv_mind' => 3]);
    choixE4($this, $elfe, 'fouiller_tresor')->assertStatus(202);
    expect(pvE4($elfe['heros']))->toBe([29, 3])
        ->and(app(TableDuSorcier::class)->fouille($elfe['quete']->fresh(), $elfe['heros']->fresh(), 1))->toBeNull();
});

// ---------------------------------------------------------------- 8. Les objets du lot : le lunarium est hors marché, réservé au classique

it('le Lunarium est au catalogue, hors marché et unique : il ne sort d\'aucune table de butin', function () {
    $lunarium = \App\Models\Objet::where('nom', 'Lunarium')->firstOrFail();
    expect($lunarium->rarete)->toBe('unique')
        ->and(data_get($lunarium->effet, 'hors_marche'))->toBeTrue()
        ->and((int) $lunarium->prix_base)->toBe(0);
});

// ---------------------------------------------------------------- 9. Le repaire des voleurs (Frozen Horror p. 4, q. 10 K)

/** Le Gremlin de la quête a volé `$slug` à `$heros` (sa ligne déjà retirée du sac, comme `MoteurDread::voler()` le fait). */
function volEnCoursE4(array $partie, Personnage $heros, string $slug): \App\Models\InstanceMonstre
{
    $objet = \App\Models\Objet::all()->first(fn ($o) => \App\Partie\Classique\CatalogueConstructeur::slug($o->nom) === $slug);
    $gremlin = $partie['quete']->instancesMonstres()->firstOrFail();
    $gremlin->update(['habillage' => ['vol_objet' => [
        'personnage_id' => $heros->id, 'objet_id' => $objet->id, 'objet_nom' => $objet->nom,
        'emplacement' => 'sac', 'quantite' => 1, 'charges' => 2, 'ameliorations' => null,
    ]]]);

    return $gremlin->fresh();
}

/** Le tour du MJ où le voleur n'est plus vu de personne : il s'échappe avec l'objet (`MoteurDread::voler()`). */
function fuiteDuVoleurE4(array $partie, \App\Models\InstanceMonstre $gremlin): void
{
    app(\App\Partie\MoteurDread::class)->voler($partie['groupe'], $partie['quete']->fresh(), $gremlin,
        new \Illuminate\Database\Eloquent\Collection([]), ['type' => 'monstre', 'id' => $gremlin->id, 'nom' => 'Gremlin des glaces']);
}

it('q. 10 K : l\'objet qu\'emporte un Gremlin enfui est rangé au repaire — le héros qui en fouille le trésor le reprend, charges comprises', function () {
    $campagne = campagneE4([
        'monstres' => [['slug' => 'gremlin-des-glaces', 'x' => 3, 'y' => 3]],
        'regles' => ['repaire_des_voleurs' => ['salle' => 'galerie']],
        'notes' => [notePiocheE4('galerie')],
    ]);
    expect(codesE4($campagne))->toBe([]);
    $partie = partieE4($this, $campagne, [['alice', 'Albrecht', 'barbare']]);
    $quete = $partie['quete'];

    fuiteDuVoleurE4($partie, volEnCoursE4($partie, $partie['heros'], 'cle-de-cristal'));
    expect(data_get($quete->fresh()->drapeaux, '_repaire_des_voleurs'))->toHaveCount(1)
        ->and($partie['heros']->inventaire()->count())->toBe(0);

    // Le fil dit où l'objet est parti, pas qu'il est perdu.
    $lignes = (new \App\Partie\JournalCombat)->depuisEvenements([[['type' => 'objet_perdu', 'monstre' => 'Gremlin des glaces', 'objet' => 'Clé de cristal', 'repaire' => 'galerie', 'cible' => ['nom' => 'Albrecht']], 'Gremlin des glaces']]);
    expect(collect($lignes)->pluck('texte')->implode(' '))->toContain('repaire');

    $quete->update(['salles_decouvertes' => [0, 1]]);
    placerE4($partie, $partie['heros'], 9, 4);
    choixE4($this, $partie, 'fouiller_tresor')->assertStatus(202);

    $ligne = $partie['heros']->inventaire()->with('objet')->get()->first(fn ($l) => $l->objet->nom === 'Clé de cristal');
    expect($ligne)->not->toBeNull()
        ->and((int) $ligne->charges)->toBe(2)
        ->and(data_get($quete->fresh()->drapeaux, '_repaire_des_voleurs'))->toBeNull();
});

it('sans repaire des voleurs, l\'objet emporté est perdu pour de bon — comme avant, et comme en RPG', function () {
    $campagne = campagneE4(['monstres' => [['slug' => 'gremlin-des-glaces', 'x' => 3, 'y' => 3]], 'notes' => [notePiocheE4('galerie')]]);
    $partie = partieE4($this, $campagne, [['alice', 'Albrecht', 'barbare']]);
    fuiteDuVoleurE4($partie, volEnCoursE4($partie, $partie['heros'], 'cle-de-cristal'));
    expect(data_get($partie['quete']->fresh()->drapeaux, '_repaire_des_voleurs'))->toBeNull();

    $partie['quete']->update(['salles_decouvertes' => [0, 1]]);
    placerE4($partie, $partie['heros'], 9, 4);
    choixE4($this, $partie, 'fouiller_tresor')->assertStatus(202);
    expect($partie['heros']->inventaire()->with('objet')->get()->contains(fn ($l) => $l->objet->nom === 'Clé de cristal'))->toBeFalse();
});

it('René, 2026-11-29 : un objet CLÉ emporté réapparaît sur SA case — dessiné sur la carte, repris au contact pour l\'action', function () {
    $campagne = campagneE4([
        'monstres' => [['slug' => 'gremlin-des-glaces', 'x' => 3, 'y' => 3]],
        'regles' => ['repaire_des_voleurs' => ['objets' => [['slug' => 'cle-de-cristal', 'x' => 10, 'y' => 4]]]],
    ]);
    expect(codesE4($campagne))->toBe([]);
    $partie = partieE4($this, $campagne, [['alice', 'Albrecht', 'barbare']]);
    $quete = $partie['quete'];

    // Un objet qui n'est pas un objet clé, sans salle de repaire : perdu, comme sans la règle.
    fuiteDuVoleurE4($partie, volEnCoursE4($partie, $partie['heros'], 'charme-lunaire'));
    expect(data_get($quete->fresh()->drapeaux, '_objets_reposes'))->toBeNull()
        ->and(data_get($quete->fresh()->drapeaux, '_repaire_des_voleurs'))->toBeNull();

    // La clé de cristal, objet clé : posée en (10, 4).
    fuiteDuVoleurE4($partie, volEnCoursE4($partie, $partie['heros'], 'cle-de-cristal'));
    expect(data_get($quete->fresh()->drapeaux, '_objets_reposes.0.x'))->toBe(10)
        ->and(data_get($quete->fresh()->drapeaux, '_objets_reposes.0.y'))->toBe(4);

    // Publiée sur la carte une fois la salle découverte.
    $quete->update(['salles_decouvertes' => [0, 1]]);
    $carte = $this->getJson("/api/groupes/{$partie['code']}/etat")->assertOk()->json('carte');
    expect($carte['objets_reposes'] ?? null)->toBe([['x' => 10, 'y' => 4, 'nom' => 'Clé de cristal']]);

    // Loin de la case : rien à reprendre ; au contact : l'action est offerte, et la clé revient intacte.
    placerE4($partie, $partie['heros'], 3, 4);
    expect(menuE4($partie, $partie['heros']))->not->toContain('reprendre_objet_0');
    placerE4($partie, $partie['heros'], 9, 4);
    expect(menuE4($partie, $partie['heros']))->toContain('reprendre_objet_0');
    choixE4($this, $partie, 'reprendre_objet_0', ['k' => 0, 'x' => 10, 'y' => 4])->assertStatus(202);

    $ligne = $partie['heros']->inventaire()->with('objet')->get()->first(fn ($l) => $l->objet->nom === 'Clé de cristal');
    expect($ligne)->not->toBeNull()
        ->and((int) $ligne->charges)->toBe(2)
        ->and(data_get($quete->fresh()->drapeaux, '_objets_reposes'))->toBeNull()
        ->and(menuE4($partie, $partie['heros']))->not->toContain('reprendre_objet_0');
});

it('objets clés ET salle : la clé revient sur sa case, le reste du butin dans la salle du repaire', function () {
    $campagne = campagneE4([
        'monstres' => [['slug' => 'gremlin-des-glaces', 'x' => 3, 'y' => 3]],
        'regles' => ['repaire_des_voleurs' => ['salle' => 'galerie', 'objets' => [['slug' => 'cle-de-cristal', 'x' => 10, 'y' => 4]]]],
    ]);
    expect(codesE4($campagne))->toBe([]);
    $partie = partieE4($this, $campagne, [['alice', 'Albrecht', 'barbare']]);
    fuiteDuVoleurE4($partie, volEnCoursE4($partie, $partie['heros'], 'charme-lunaire'));
    fuiteDuVoleurE4($partie, volEnCoursE4($partie, $partie['heros'], 'cle-de-cristal'));
    $drapeaux = $partie['quete']->fresh()->drapeaux;
    expect(collect($drapeaux['_repaire_des_voleurs'] ?? [])->pluck('objet_nom')->all())->toBe(['Charme lunaire'])
        ->and(collect($drapeaux['_objets_reposes'] ?? [])->pluck('objet_nom')->all())->toBe(['Clé de cristal']);
});

it('le repaire des voleurs se valide : une salle ouverte qui se fouille, des objets clés du catalogue sur une case jouable', function (mixed $valeur, array $regles, string $code) {
    expect(codesE4(campagneE4(['regles' => ['repaire_des_voleurs' => $valeur, ...$regles]])))->toContain($code);
})->with([
    'ni salle ni objets' => [[], [], 'valeur_invalide'],
    'salle inconnue' => [['salle' => 'nulle-part'], [], 'salle_inconnue'],
    'pas un objet' => ['galerie', [], 'type_invalide'],
    'une salle sans fouille' => [['salle' => 'galerie'], ['sans_fouille' => ['galerie']], 'valeur_invalide'],
    'un objet inconnu' => [['objets' => [['slug' => 'bidule', 'x' => 10, 'y' => 4]]], [], 'catalogue_inconnu'],
    'un objet deux fois' => [['objets' => [['slug' => 'cle-de-cristal', 'x' => 10, 'y' => 4], ['slug' => 'cle-de-cristal', 'x' => 9, 'y' => 4]]], [], 'valeur_invalide'],
    'une case hors du plateau' => [['objets' => [['slug' => 'cle-de-cristal', 'x' => 99, 'y' => 4]]], [], 'hors_plateau'],
    'une liste vide' => [['objets' => []], [], 'valeur_invalide'],
]);

it('quête « passages » sans escalier ni sortie : le vote « Quitter le donjon — proposer au groupe » n\'est pas offert en classique (lot E4, remarque 3)', function () {
    $campagne = campagneE4([
        'monstres' => [['slug' => 'squelette', 'x' => 10, 'y' => 5]],
        'depart' => ['type' => 'salle', 'x' => 7, 'y' => 3],
        'fin' => ['type' => 'passages', 'passage' => 0, 'libelle' => 'Passer le miroir.'],
        'regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'miroir' => true, 'si_porte' => 'charme-lunaire']]],
    ]);
    $partie = partieE4($this, $campagne, [['alice', 'Albrecht', 'barbare', []]]);
    // Donjon vidé : l'anti-blocage libère « la sortie » — qui n'existe pas dans cette quête. Le menu du départ, lu tandis
    // qu'un monstre vivait encore, est jeté : ce qui vient d'un vrai coup (`relancerApresResolution`), jamais d'un UPDATE nu.
    $partie['quete']->instancesMonstres()->update(['etat' => 'vaincu']);
    \Illuminate\Support\Facades\Cache::flush();

    $ids = collect($this->getJson("/api/groupes/{$partie['code']}/menu")->assertOk()->json('menu.options'))->pluck('id');

    expect($ids)->not->toContain('quitter_donjon');

    // Le résolveur le refuse aussi : le menu n'offre pas ce que le résolveur écarterait.
    $this->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => 'quitter_donjon'])->assertStatus(422);
});
