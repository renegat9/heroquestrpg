<?php

declare(strict_types=1);

use App\Engine\Des\LanceurDes;
use App\Engine\MotsClesAdversaires;
use App\Models\Condition;
use App\Models\GroupeMercenaire;
use App\Models\InstanceMonstre;
use App\Models\Groupe;
use App\Models\Mercenaire;
use App\Models\Monstre;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Arene\GroupesArene;
use App\Partie\CatalogueExtensions;
use App\Partie\Classique\ValidationCampagne;
use App\Partie\MaledictionLoupGarou;
use App\Partie\ResolveurTour;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\ConditionSeeder;
use Database\Seeders\MercenaireSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\SortSeeder;
use Database\Seeders\TerrainSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Classique\DocumentExemple;

/*
 * LES FIGURES ET LES ALLIÉS DU LOT E4-D (mode classique, 2026-11-28) : trois règles des livrets.
 *
 *  1. Le Gardien du réservoir (*Jungles of Delthrak* F9907 p. 33, quête 11, note E) : endormi, il s'éveille à l'entrée d'un héros
 *     dans sa salle ou quand on l'attaque ; une fois tous tombés, on boit à la source (un dé : soin, maximum d'Esprit, maximum de
 *     Corps) ; une seconde gorgée reprend le maximum et coûte 3 PV.
 *  2. Vander, l'elfe captif (*The Crypt of Perpetual Darkness* G1798 p. 9, quête 2) : les stats de la carte de l'Elfe, et deux
 *     dés rouges pour bouger, une fois libéré.
 *  3. La morsure du loup-garou (*The Mage of the Mirror* F7539 p. 10) : le coup qui porte maudit le héros, sans jet.
 *
 * Tout est réservé au classique : aucune de ces figures ne sort d'un tirage du RPG, et la morsure n'existe que dans une quête
 * construite. Les parties sont des quêtes CONSTRUITES démarrées par la vraie route ; les actions passent par le résolveur.
 */
beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null, 'services.gemini.api_key' => null]);
    $this->seed([ClasseHerosSeeder::class, MobilierSeeder::class, MonstreSeeder::class, PiegeSeeder::class, TerrainSeeder::class,
        ObjetSeeder::class, SortSeeder::class, ConditionSeeder::class, MercenaireSeeder::class]);
});

// ─── Plateaux inventés (DocumentExemple) ─────────────────────────────────────────────────────────────────────────────

/** La galerie (x 7–10, y 2–5) porte les deux gardiens, une mare en (9, 5) ; la porte (6, 3) ouvre sur elle. */
function campagneGardiensE4D(array $cases = [[8, 3], [9, 3]]): array
{
    $campagne = DocumentExemple::campagne();
    $quete = $campagne['quetes'][0];
    $quete['monstres'] = array_map(fn (array $c) => ['slug' => 'gardien-du-reservoir', 'x' => $c[0], 'y' => $c[1], 'inactif' => true], $cases);
    $quete['terrain'] = [['slug' => 'mare', 'x' => 9, 'y' => 5]];
    $quete['notes'] = [
        ['repere' => 'E', 'quand' => ['declencheur' => 'entree', 'cible' => ['salle' => 'galerie']],
            'alors' => [['effet' => 'eveiller', 'monstres' => [0, 1]]]],
        ['repere' => 'F', 'quand' => ['declencheur' => 'morts', 'cible' => ['monstres' => [0, 1]]],
            'alors' => [['effet' => 'drapeau', 'nom' => 'gardiens_vaincus']]],
    ];
    $quete['gestes'] = [
        ['libelle' => 'Boire à la source', 'salle' => 'galerie', 'par_heros' => true, 'pres_de_la_mare' => true,
            'si_drapeau' => 'gardiens_vaincus',
            'alors' => [['effet' => 'jet', 'des' => 1, 'issues' => [
                ['de' => 1, 'a' => 4, 'alors' => [['effet' => 'soigner', 'body' => 'tout']]],
                ['de' => 5, 'a' => 5, 'alors' => [['effet' => 'maximum', 'cle' => 'source', 'mind' => 1]]],
                ['de' => 6, 'a' => 6, 'alors' => [['effet' => 'maximum', 'cle' => 'source', 'body' => 1]]],
            ]]]],
        ['libelle' => 'Boire une seconde fois', 'salle' => 'galerie', 'pres_de_la_mare' => true,
            'si_drapeau' => 'gardiens_vaincus', 'apres_geste' => 0,
            'alors' => [['effet' => 'reprendre_maximum', 'cle' => 'source'], ['effet' => 'degats', 'body' => 3]]],
    ];
    $quete['fin'] = ['type' => 'vaincre', 'cibles' => [0, 1], 'libelle' => 'Vaincre les gardiens du réservoir.'];
    $campagne['quetes'][0] = $quete;

    return $campagne;
}

/** Vander, captif de la galerie (9, 3) ; un gobelin de l'entrée sert de cible de fin. */
function campagneVanderE4D(): array
{
    $campagne = DocumentExemple::campagne();
    $quete = $campagne['quetes'][0];
    $quete['captif'] = ['mercenaire' => 'vander', 'x' => 9, 'y' => 3];
    $quete['terrain'] = [];
    $campagne['quetes'][0] = $quete;

    return $campagne;
}

/** Un loup-garou de la galerie (8, 3) : la quête 7 du livret le tire en errant ; ici il est posé à demeure. */
function campagneLoupE4D(): array
{
    $campagne = DocumentExemple::campagne();
    $quete = $campagne['quetes'][0];
    $quete['monstres'] = [['slug' => 'loup-garou', 'x' => 8, 'y' => 3]];
    $quete['terrain'] = [];
    $quete['fin'] = ['type' => 'vaincre', 'cibles' => [0], 'libelle' => 'Vaincre le loup-garou.'];
    $campagne['quetes'][0] = $quete;

    return $campagne;
}

/** @return list<string> les codes de refus de la validation (vide = le document passe) */
function codesE4D(array $campagne): array
{
    return array_column(app(ValidationCampagne::class)->valider($campagne), 'code');
}

/** @return list<array{chemin: string, code: string}> les refus, chemin compris */
function refusE4D(array $campagne): array
{
    return array_map(fn (array $r) => ['chemin' => $r['chemin'], 'code' => $r['code']], app(ValidationCampagne::class)->valider($campagne));
}

// ─── La partie : une quête construite démarrée par la vraie route ───────────────────────────────────────────────────

/** @return array{code: string, groupe: Groupe, quete: Quete, heros: Personnage} */
function partieE4D(object $test, array $campagne, int $mind = 2, int $body = 8): array
{
    app(CampagnesConstruites::class)->enregistrer($campagne);
    $alice = connecterJoueur('alice');
    $heros = Personnage::create([
        'joueur_id' => $alice->id, 'nom' => 'Albrecht', 'classe' => 'barbare', 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => $body, 'pv_body' => $body, 'pv_mind_max' => $mind, 'pv_mind' => $mind,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
    $code = $test->postJson('/api/classique', ['nom' => 'Les Essayeurs', 'campagne' => 'campagne-d-essai', 'personnage_id' => $heros->id])
        ->assertCreated()->json('groupe.identifiant');
    $groupe = Groupe::where('identifiant', $code)->firstOrFail();
    $test->postJson("/api/groupes/{$code}/quetes")->assertCreated();
    $quete = Quete::findOrFail($groupe->refresh()->quete_courante_id);

    return compact('code', 'groupe', 'quete', 'heros');
}

/** Le héros se place sur (x, y), le menu est refait, et l'on rend ses options. */
function menuE4D(object $test, array $partie, ?int $x = null, ?int $y = null): \Illuminate\Support\Collection
{
    if ($x !== null) {
        $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->update(['position_x' => $x, 'position_y' => $y]);
    }
    Cache::forget(\App\Jobs\GenererMenu::cleDuHeros($partie['groupe'], $partie['heros']));

    return collect($test->getJson("/api/groupes/{$partie['code']}/menu")->assertOk()->json('menu.options'));
}

function choixE4D(object $test, array $partie, string $option, array $parametres = []): \Illuminate\Testing\TestResponse
{
    return $test->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => $option, ...($parametres === [] ? [] : ['parametres' => $parametres])]);
}

/** Le héros entre dans la galerie par sa porte (6, 3) : il l'ouvre depuis la case, puis passe (dés imposés : 6). */
function entrerDansLaGalerieE4D(object $test, array $partie): void
{
    menuE4D($test, $partie, 6, 3);
    choixE4D($test, $partie, 'ouvrir_porte_6_3_e')->assertAccepted();
    desFiges(array_fill(0, 40, 6));
    menuE4D($test, $partie, 6, 3);
    choixE4D($test, $partie, 'se_deplacer', ['x' => 7, 'y' => 3])->assertStatus(202);
}

/** Les gardiens de la quête, dans l'ordre de leur rang. */
function gardiensE4D(Quete $quete)
{
    return $quete->instancesMonstres()->with('monstre')->orderBy('id')->get()->filter(fn (InstanceMonstre $i) => $i->monstre?->nom_base === 'Gardien du réservoir')->values();
}

/** Le héros de la partie, après une lecture fraîche de sa ligne. */
function herosE4D(Personnage $heros): array
{
    $heros = $heros->fresh();

    return ['body' => (int) $heros->pv_body, 'body_max' => (int) $heros->pv_body_max, 'mind' => (int) $heros->pv_mind, 'mind_max' => (int) $heros->pv_mind_max];
}

// ─── 1. Le catalogue et les registres ───────────────────────────────────────────────────────────────────────────────

it('porte le Gardien du réservoir et le Loup-garou avec les valeurs de leurs livrets, réservés au classique', function () {
    $gardien = Monstre::where('nom_base', 'Gardien du réservoir')->firstOrFail();
    expect([$gardien->deplacement, $gardien->attaque, $gardien->defense, $gardien->pv_body, $gardien->pv_mind])->toBe([6, 5, 4, 3, 0])
        ->and($gardien->cout)->toBe(0)
        ->and((array) $gardien->capacites)->toBe(['passif_jusqua' => ['declencheur' => 'attaque_du_groupe']])
        ->and(Monstre::RESERVES_AU_CLASSIQUE)->toContain('Gardien du réservoir', 'Loup-garou');

    $loup = Monstre::where('nom_base', 'Loup-garou')->firstOrFail();
    expect([$loup->deplacement, $loup->attaque, $loup->defense, $loup->pv_body, $loup->pv_mind])->toBe([9, 6, 3, 5, 1])
        ->and($loup->cout)->toBe(0)
        ->and($loup->grande_taille)->toBe(['l' => 1, 'h' => 2])
        ->and((array) $loup->capacites)->toContain('charge', MotsClesAdversaires::MORSURE_LOUP_GAROU);
});

it('réserve Vander au classique : un captif figurine à l\'Attaque et à la Défense de l\'Elfe, qui marche à deux dés rouges', function () {
    $vander = Mercenaire::where('nom', 'Vander')->firstOrFail();

    expect([$vander->attaque, $vander->defense, $vander->pv_body, $vander->pv_mind])->toBe([2, 2, 6, 4])
        ->and($vander->captif)->toBeTrue()
        ->and($vander->mode_captif)->toBe(Mercenaire::MODE_CAPTIF_FIGURINE)
        ->and($vander->octroi_seul)->toBeTrue()
        ->and((array) $vander->capacites)->toBe([GroupeMercenaire::DEPLACEMENT_DEUX_DES_ROUGES])
        ->and(Mercenaire::RESERVES_AU_CLASSIQUE)->toContain('Vander');

    expect(array_key_exists('Vander', (array) config('symboles_allies.absents')))->toBeTrue('Vander : une raison écrite, pas un jeton inventé');
});

it('aucune figure ni aucun allié du lot E4-D ne sort d\'un tirage du RPG, ni de la fiche de boîte', function () {
    $nouveaux = ['Gardien du réservoir', 'Loup-garou'];

    foreach ($nouveaux as $nom) {
        expect(Monstre::where('nom_base', $nom)->value('cout'))->toBe(0, "« {$nom} » : un coût non nul le laisserait tirer par le RPG");
    }
    $tiresParLeRpg = Monstre::where('cout', '>', 0)->pluck('nom_base')->all();
    expect(array_intersect(['Gardien du réservoir', 'Loup-garou'], $tiresParLeRpg))->toBe([]);

    // La fiche de boîte (ⓘ, MJ IA, livret) n'annonce que ce qu'une quête générée peut mettre en jeu.
    $fiches = json_encode(app(CatalogueExtensions::class)->fiches(), JSON_UNESCAPED_UNICODE);
    expect($fiches)->not->toContain('Gardien du réservoir')->and($fiches)->not->toContain('Loup-garou');

    expect(Mercenaire::where('nom', 'Vander')->value('octroi_seul'))->toBeTrue();
});

it('l\'arène ignore les figures et les alliés du lot E4-D : ni le tournoi, ni le Monster vs Monster', function () {
    $nouvelles = ['Gardien du réservoir', 'Loup-garou'];
    expect(array_values(array_intersect(GroupesArene::ROSTER_DEFENDER, $nouvelles)))->toBe([]);

    $roster = app(GroupesArene::class)->monstresDuRoster()->pluck('nom_base')->all();
    expect(array_values(array_intersect($roster, $nouvelles)))->toBe([]);
});

it('la morsure n\'existe qu\'en quête construite : une figure hors quête ne maudit personne', function () {
    // Une figure qui porte la capacité, sans quête : aucun coup ne la fait lire (le garde-fou du lecteur).
    $loup = Monstre::where('nom_base', 'Loup-garou')->firstOrFail();
    $instance = new InstanceMonstre(['quete_id' => null]);
    $instance->setRelation('monstre', $loup);
    $heros = Personnage::create(['joueur_id' => connecterJoueur('bob')->id, 'nom' => 'Brunn', 'classe' => 'barbare', 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 8, 'pv_body' => 8, 'pv_mind_max' => 2, 'pv_mind' => 2,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4]);

    expect($instance->aCapacite(MaledictionLoupGarou::CAPACITE_MORSURE))->toBeTrue()
        ->and(app(MaledictionLoupGarou::class)->morsure($instance, $heros))->toBeFalse()
        ->and(MaledictionLoupGarou::estMaudit($heros->fresh()))->toBeFalse();
});

// ─── 2. La validation : chaque refus nomme ce qui cloche ────────────────────────────────────────────────────────────

it('valide la source et les gardiens ; refuse une gorgée sans mare, un geste qui se suit lui-même, un maximum sans clé', function () {
    expect(codesE4D(campagneGardiensE4D()))->toBe([]);

    $sansMare = campagneGardiensE4D();
    $sansMare['quetes'][0]['terrain'] = [];
    expect(refusE4D($sansMare))->toContain(['chemin' => 'quetes.0.gestes.0.pres_de_la_mare', 'code' => ValidationCampagne::VALEUR_INVALIDE]);

    $soiMeme = campagneGardiensE4D();
    $soiMeme['quetes'][0]['gestes'][1]['apres_geste'] = 1;
    expect(codesE4D($soiMeme))->toContain(ValidationCampagne::VALEUR_INVALIDE);

    $horsListe = campagneGardiensE4D();
    $horsListe['quetes'][0]['gestes'][1]['apres_geste'] = 7;
    expect(codesE4D($horsListe))->toContain(ValidationCampagne::CIBLE_INCONNUE);

    $sansCle = campagneGardiensE4D();
    unset($sansCle['quetes'][0]['gestes'][0]['alors'][0]['issues'][1]['alors'][0]['cle']);
    expect(codesE4D($sansCle))->toContain(ValidationCampagne::CLE_MANQUANTE);

    $sansGain = campagneGardiensE4D();
    $sansGain['quetes'][0]['gestes'][0]['alors'][0]['issues'][1]['alors'] = [['effet' => 'maximum', 'cle' => 'source']];
    expect(codesE4D($sansGain))->toContain(ValidationCampagne::VALEUR_INVALIDE);

    $reprise = campagneGardiensE4D();
    $reprise['quetes'][0]['gestes'][1]['alors'] = [['effet' => 'reprendre_maximum']];
    expect(codesE4D($reprise))->toContain(ValidationCampagne::CLE_MANQUANTE);
});

it('valide Vander comme captif de la quête ; un mercenaire qui n\'est pas captif reste refusé', function () {
    expect(codesE4D(campagneVanderE4D()))->toBe([]);

    $pasCaptif = campagneVanderE4D();
    $pasCaptif['quetes'][0]['captif']['mercenaire'] = \Illuminate\Support\Str::slug(Mercenaire::where('captif', false)->value('nom'));
    expect(codesE4D($pasCaptif))->toContain(ValidationCampagne::VALEUR_INVALIDE);
});

it('valide le loup-garou comme errant de la quête 7, comme le livret le pose', function () {
    $errant = DocumentExemple::campagne();
    $errant['quetes'][0]['monstre_errant'] = 'loup-garou';
    expect(codesE4D($errant))->toBe([]);
});

// ─── 3. En jeu : les gardiens ───────────────────────────────────────────────────────────────────────────────────────

it('EN JEU : endormis, les gardiens ne bougent pas ; un héros qui entre dans la galerie les éveille, et la note le dit', function () {
    $partie = partieE4D($this, campagneGardiensE4D());
    expect(gardiensE4D($partie['quete'])->every(fn (InstanceMonstre $g) => $g->passif_etat === null || ($g->passif_etat['eveille'] ?? false) === false))->toBeTrue();

    entrerDansLaGalerieE4D($this, $partie);

    $gardiens = gardiensE4D($partie['quete']->fresh());
    expect($gardiens)->toHaveCount(2)
        ->and($gardiens->every(fn (InstanceMonstre $g) => ($g->passif_etat['eveille'] ?? false) === true))->toBeTrue('l\'entrée éveille les deux gardiens');
});

it('EN JEU : attaquer un gardien endormi, du seuil de la porte, éveille toute la salle — sans qu\'un héros y entre', function () {
    // Un gardien sur (7, 3), la case qui touche la porte (6, 3) : le héros l'attaque du seuil, sans entrer dans la galerie.
    $partie = partieE4D($this, campagneGardiensE4D([[7, 3], [9, 3]]));
    menuE4D($this, $partie, 6, 3);
    choixE4D($this, $partie, 'ouvrir_porte_6_3_e')->assertAccepted();
    // Ouvrir la porte prend l'action : l'attaque se fait au tour suivant.
    $partie['quete']->etatsPersonnages()->update(['a_agi' => false, 'a_deplace' => false, 'a_joue' => false]);

    $gardiens = gardiensE4D($partie['quete']->fresh());
    expect($gardiens->some(fn (InstanceMonstre $g) => ($g->passif_etat['eveille'] ?? false) === true))->toBeFalse('endormis, avant tout coup');

    $options = menuE4D($this, $partie, 6, 3);
    $attaque = $options->firstWhere('id', 'attaquer');
    expect($attaque)->not->toBeNull('un gardien endormi, révélé par la porte ouverte, est une cible : le menu ne l\'écarte pas');

    desFiges(array_fill(0, 40, 4));
    choixE4D($this, $partie, (string) $attaque['id'], ['cible_id' => $gardiens->first()->id])->assertStatus(202);

    $gardiens = gardiensE4D($partie['quete']->fresh());
    expect($gardiens->every(fn (InstanceMonstre $g) => ($g->passif_etat['eveille'] ?? false) === true))->toBeTrue('la salle entière s\'éveille à la première attaque');
});

// ─── 4. En jeu : la source à boire ──────────────────────────────────────────────────────────────────────────────────

/**
 * Les gardiens sont tombés (drapeau posé comme la note `morts` le pose). `$corpsCourant` (sinon le maximum) règle les PV du moment :
 * un héros blessé, pour tester la gorgée qui rend tout le Corps.
 */
function sourceOuverteE4D(object $test, int $mind = 2, int $bodyMax = 8, ?int $corpsCourant = null): array
{
    $partie = partieE4D($test, campagneGardiensE4D(), $mind, $bodyMax);
    $partie['heros']->update(['pv_body' => $corpsCourant ?? $bodyMax]);
    $partie['quete']->poserDrapeau('gardiens_vaincus');

    return $partie;
}

it('EN JEU : la source n\'est offerte qu\'après la victoire, au contact de la mare, et se boit une fois par héros', function () {
    $partie = partieE4D($this, campagneGardiensE4D());
    $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->update(['position_x' => 7, 'position_y' => 4]);
    expect(menuE4D($this, $partie, 7, 4)->firstWhere('id', 'geste_0'))->toBeNull('pas de victoire : rien à boire');

    $partie['quete']->poserDrapeau('gardiens_vaincus');
    expect(menuE4D($this, $partie, 7, 4)->firstWhere('id', 'geste_0'))->toBeNull('loin de la mare : pas de geste');

    expect(menuE4D($this, $partie, 9, 4)->firstWhere('id', 'geste_0')['libelle'] ?? null)->toBe('Boire à la source');
});

it('EN JEU : le dé de 5 relève le maximum d\'Esprit de 1, sans toucher la valeur courante ; la seconde gorgée le reprend et coûte 3 PV', function () {
    $partie = sourceOuverteE4D($this, mind: 2, bodyMax: 8);
    menuE4D($this, $partie, 9, 4);
    desFiges([5, ...array_fill(0, 20, 3)]);
    choixE4D($this, $partie, 'geste_0')->assertAccepted();

    expect(herosE4D($partie['heros']))->toMatchArray(['mind' => 2, 'mind_max' => 3, 'body' => 8, 'body_max' => 8]);

    // La seconde gorgée : le geste n° 1 se propose à ce héros, le geste n° 0 ne se propose plus. L'action a été dépensée
    // à la première gorgée : un nouveau tour la rend au héros.
    $partie['quete']->etatsPersonnages()->update(['a_agi' => false]);
    $options = menuE4D($this, $partie, 9, 4);
    expect($options->firstWhere('id', 'geste_0'))->toBeNull('une fois par héros')
        ->and($options->firstWhere('id', 'geste_1')['libelle'] ?? null)->toBe('Boire une seconde fois');

    choixE4D($this, $partie, 'geste_1')->assertAccepted();
    expect(herosE4D($partie['heros']))->toMatchArray(['mind_max' => 2, 'mind' => 2, 'body' => 5, 'body_max' => 8]);
});

it('EN JEU : le dé de 6 relève le maximum de Corps, sans soigner la valeur courante', function () {
    $partie = sourceOuverteE4D($this, mind: 2, bodyMax: 8, corpsCourant: 4);
    menuE4D($this, $partie, 9, 4);
    desFiges([6, ...array_fill(0, 20, 3)]);
    choixE4D($this, $partie, 'geste_0')->assertAccepted();

    expect(herosE4D($partie['heros']))->toMatchArray(['body' => 4, 'body_max' => 9, 'mind_max' => 2]);
});

it('EN JEU : le dé de 1 à 4 rend tout le Corps perdu, sans toucher au maximum', function () {
    $partie = sourceOuverteE4D($this, mind: 2, bodyMax: 8, corpsCourant: 3);
    menuE4D($this, $partie, 9, 4);
    desFiges([2, ...array_fill(0, 20, 3)]);
    choixE4D($this, $partie, 'geste_0')->assertAccepted();

    expect(herosE4D($partie['heros']))->toMatchArray(['body' => 8, 'body_max' => 8, 'mind_max' => 2]);
});

// ─── 5. En jeu : Vander ─────────────────────────────────────────────────────────────────────────────────────────────

it('EN JEU : Vander, libéré au contact, marche à la SOMME de deux dés rouges, et n\'attaque pas', function () {
    $partie = partieE4D($this, campagneVanderE4D());
    $captif = GroupeMercenaire::where('groupe_id', $partie['groupe']->id)->firstOrFail();
    expect($captif->etat)->toBe('captif');

    menuE4D($this, $partie, 9, 4);
    $liberer = menuE4D($this, $partie, 9, 4)->firstWhere('type', 'liberer_captif');
    expect($liberer)->not->toBeNull();
    choixE4D($this, $partie, $liberer['id'])->assertJsonPath('resultat.type', 'captif_libere');

    $captif->refresh();
    expect($captif->etat)->toBe('actif')->and((int) $captif->recruteur_personnage_id)->toBe($partie['heros']->id);

    $captif->update(['a_joue' => false, 'a_deplace' => false, 'a_agi' => false]);
    app()->instance(LanceurDes::class, new \App\Engine\Des\LanceurDeterministe([3, 4, ...array_fill(0, 20, 6)]));
    $menu = app(\App\Partie\MenuMoteur::class)->genererMenuAllie($partie['groupe']->fresh(), $partie['quete']->fresh(), $captif->fresh());
    $options = collect($menu['options'] ?? $menu);

    expect($options->firstWhere('id', 'se_deplacer_case_allie')['parametres']['portee'])->toBe(7)
        ->and((int) $captif->fresh()->deplacement_tire)->toBe(7)
        ->and($options->firstWhere('id', 'attaquer_allie'))->toBeNull();
});

// ─── 6. En jeu : la morsure ─────────────────────────────────────────────────────────────────────────────────────────

/** Un coup du loup-garou sur le héros, par le résolveur : deux dés d'attaque, des dés de défense au choix. */
function coupDuLoupE4D(object $test, array $partie, array $des): array
{
    $loup = $partie['quete']->instancesMonstres()->with('monstre')->firstOrFail();
    $cible = $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->firstOrFail();
    desFiges($des);

    return (new ReflectionMethod(ResolveurTour::class, 'resoudreAttaqueMonstre'))->invoke(
        app(ResolveurTour::class), $partie['groupe'], $loup, $cible, 2, [], 'Loup-garou',
    );
}

it('EN JEU : le coup du loup-garou qui PORTE maudit le héros, sans jet ; une seconde morsure ne repose pas la condition', function () {
    $partie = partieE4D($this, campagneLoupE4D(), mind: 2, body: 8);
    $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->update(['position_x' => 7, 'position_y' => 3]);

    // Deux crânes (1) non bloqués : la morsure porte.
    $premier = coupDuLoupE4D($this, $partie, [1, 1, ...array_fill(0, 12, 1)]);
    expect((int) $premier['degats'])->toBeGreaterThan(0)
        ->and(collect($premier['conditions_posees'])->pluck('nom')->all())->toContain('Malédiction du loup-garou')
        ->and(MaledictionLoupGarou::estMaudit($partie['heros']->fresh()))->toBeTrue();

    // Déjà maudit : une autre morsure qui porte ne repose rien.
    $encore = coupDuLoupE4D($this, $partie, [1, 1, ...array_fill(0, 12, 1)]);
    expect((int) $encore['degats'])->toBeGreaterThan(0)
        ->and(collect($encore['conditions_posees'] ?? [])->pluck('nom')->all())->not->toContain('Malédiction du loup-garou');
});

it('EN JEU : un coup que les boucliers arrêtent ne blesse pas, et ne maudit personne', function () {
    $partie = partieE4D($this, campagneLoupE4D(), mind: 2, body: 8);
    $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->update(['position_x' => 7, 'position_y' => 3]);

    // Deux crânes arrêtés par des boucliers blancs : aucun PV perdu, donc aucune morsure.
    $bloque = coupDuLoupE4D($this, $partie, [1, 1, ...array_fill(0, 12, 4)]);
    expect((int) $bloque['degats'])->toBe(0)
        ->and(MaledictionLoupGarou::estMaudit($partie['heros']->fresh()))->toBeFalse();
});

it('la malédiction de la morsure se lève comme celle du sort : son remède est au catalogue', function () {
    $remedes = \App\Models\Objet::whereIn('nom', ['Potion d\'aconit', 'Potion de restauration supérieure'])->pluck('nom')->all();
    expect($remedes)->toHaveCount(2);

    $condition = Condition::where('nom', 'Malédiction du loup-garou')->firstOrFail();
    expect((string) $condition->description)->toContain('Potion d\'aconit');
});
