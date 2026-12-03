<?php

declare(strict_types=1);

use App\Models\Groupe;
use App\Models\InstanceMonstre;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Classique\VerrouDeSortie;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\TerrainSeeder;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Classique\DocumentExemple;

/*
 * `quete.sortie` DIT LA VÉRITÉ (lot E4, remarque 1, 2026-11-29). La partie d'essai a montré un payload qui disait « ouverte »
 * devant une porte scellée, « escalier » pour une sortie qui n'en avait pas, et « quittez le donjon » pour une porte cachée.
 * Chaque cas ci-dessous fixe ce que le serveur publie : par où l'on sort, si c'est fermé et pourquoi, si ce n'est pas encore là.
 * Plateau de `DocumentExemple`, INVENTÉ.
 */
beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null, 'services.gemini.api_key' => null]);
    $this->seed([ClasseHerosSeeder::class, MobilierSeeder::class, MonstreSeeder::class, PiegeSeeder::class, TerrainSeeder::class]);
});

/** La campagne d'essai, sa première quête ayant la sortie donnée. Derrière la porte (10, 5), un bloc : le bord est muré. */
function campagneAvecSortie(?array $sortie): array
{
    $campagne = DocumentExemple::campagne();
    $campagne['quetes'][0]['sortie'] = $sortie;
    $campagne['quetes'][0]['blocs'][] = ['x' => 10, 'y' => 6];

    return $campagne;
}

/**
 * Une partie de la quête 1 (un héros, mode classique). Les monstres tombent si `$vaincre` : l'objectif est alors accompli.
 *
 * @return array{code: string, groupe: Groupe, quete: Quete, heros: Personnage}
 */
function partieAvecSortie(object $test, array $campagne, bool $vaincre = true): array
{
    app(CampagnesConstruites::class)->enregistrer($campagne);
    $alice = connecterJoueur('alice');
    $heros = Personnage::create([
        'joueur_id' => $alice->id, 'nom' => 'Albrecht', 'classe' => 'barbare', 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 8, 'pv_body' => 8, 'pv_mind_max' => 2, 'pv_mind' => 2,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
    $code = $test->postJson('/api/classique', ['nom' => 'Les Essayeurs', 'campagne' => 'campagne-d-essai', 'personnage_id' => $heros->id])
        ->assertCreated()->json('groupe.identifiant');
    $groupe = Groupe::where('identifiant', $code)->firstOrFail();
    $test->postJson("/api/groupes/{$code}/quetes")->assertCreated();
    $quete = Quete::findOrFail($groupe->refresh()->quete_courante_id);

    if ($vaincre) {
        InstanceMonstre::where('quete_id', $quete->id)->update(['etat' => 'vaincu']);
    }

    return ['code' => $code, 'groupe' => $groupe, 'quete' => $quete, 'heros' => $heros];
}

/** Le bloc `quete.sortie` tel que l'état de groupe le publie. */
function sortiePubliee(object $test, string $code): array
{
    return $test->getJson("/api/groupes/{$code}/etat")->assertOk()->json('quete.sortie');
}

it('escalier, objectif accompli, rien ne ferme : « ouverte », par l\'escalier, sans verrou', function () {
    ['code' => $code] = partieAvecSortie($this, campagneAvecSortie(null));

    $sortie = sortiePubliee($this, $code);

    expect($sortie['ouverte'])->toBeTrue()
        ->and($sortie['type'])->toBe('escalier')
        ->and($sortie['lieu'])->toBe('l\'escalier')
        ->and($sortie['cachee'])->toBeFalse()
        ->and($sortie['verrouillee'])->toBeFalse()
        ->and($sortie['verrou'])->toBeNull()
        ->and($sortie['consigne'])->toBe('Objectif accompli : quittez le donjon par l\'escalier.');
});

it('porte de sortie SCELLÉE : pas « ouverte », « la porte de sortie », le verrou dit POURQUOI, la consigne ne l\'ordonne pas', function () {
    ['code' => $code] = partieAvecSortie($this, campagneAvecSortie(['type' => 'porte', 'x' => 10, 'y' => 5, 'cote' => 's', 'verrou' => ['type' => 'note']]));

    $sortie = sortiePubliee($this, $code);

    expect($sortie['ouverte'])->toBeFalse()
        ->and($sortie['type'])->toBe('porte')
        ->and($sortie['lieu'])->toBe('la porte de sortie')
        ->and($sortie['verrouillee'])->toBeTrue()
        ->and($sortie['verrou']['type'])->toBe('note')
        ->and($sortie['verrou']['libelle'])->toContain('scellée')
        ->and($sortie['consigne'])->toBe('Objectif accompli : la porte de sortie est scellée : seule une note peut l\'ouvrir.');
});

it('porte CACHÉE : rien de son lieu ni de son verrou n\'est publié, la consigne dit qu\'elle reste à trouver', function () {
    $campagne = campagneAvecSortie([
        'type' => 'porte', 'x' => 10, 'y' => 5, 'cote' => 's', 'cachee_jusqua' => 'drapeau_inconnu', 'verrou' => ['type' => 'note'],
    ]);
    // Le drapeau qui fait paraître la sortie doit être posé par une note de la quête (sinon la sortie n'existerait jamais).
    $campagne['quetes'][0]['notes'] = [
        ['repere' => 'A', 'quand' => ['declencheur' => 'tour_du_mj', 'cible' => ['tour' => 1]], 'alors' => [['effet' => 'drapeau', 'nom' => 'drapeau_inconnu']]],
    ];
    ['code' => $code] = partieAvecSortie($this, $campagne);

    $sortie = sortiePubliee($this, $code);

    expect($sortie['cachee'])->toBeTrue()
        ->and($sortie['ouverte'])->toBeFalse()
        ->and($sortie['type'])->toBeNull()
        ->and($sortie['lieu'])->toBeNull()
        ->and($sortie['verrouillee'])->toBeFalse()
        ->and($sortie['verrou'])->toBeNull()
        ->and($sortie['consigne'])->toBe('Objectif accompli : la sortie reste à trouver.');
});

it('une quête sans aucune case de sortie (« passages », sans escalier) ne dit ni « ouverte » ni « quittez le donjon »', function () {
    $campagne = DocumentExemple::campagne();
    $campagne['quetes'][0]['depart'] = ['type' => 'salle', 'x' => 7, 'y' => 3];
    $campagne['quetes'][0]['fin'] = ['type' => 'passages', 'passage' => 0, 'libelle' => 'Passer le miroir.'];
    $campagne['quetes'][0]['regles'] = ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5], 'miroir' => true]]];
    ['code' => $code] = partieAvecSortie($this, $campagne);

    $sortie = sortiePubliee($this, $code);

    expect($sortie['ouverte'])->toBeFalse()
        ->and($sortie['type'])->toBeNull()
        ->and($sortie['lieu'])->toBeNull()
        ->and($sortie['consigne'])->toBeNull()
        ->and($sortie['salle_depart_requise'])->toBeFalse()
        ->and($sortie['rassemble'])->toBeTrue();
});

it('en classique, jamais « Rejoignez la salle de départ » : c\'est un mode RPG (sortie en personne)', function () {
    ['code' => $code] = partieAvecSortie($this, campagneAvecSortie(['type' => 'porte', 'x' => 10, 'y' => 5, 'cote' => 's']), vaincre: false);

    $sortie = sortiePubliee($this, $code);

    expect($sortie['salle_depart_requise'])->toBeFalse()
        ->and($sortie['absents'])->toBe([])
        ->and($sortie['consigne'])->toBeNull();
});

it('la porte à CLÉ : « fermée à clé » et l\'objet qui l\'ouvre, décidés par le serveur ; sans l\'objet, la phrase reste juste', function () {
    expect(VerrouDeSortie::libelle(['type' => 'cle', 'objet_id' => 999999]))->toBe('fermée à clé : il faut la clé, portée par un héros')
        ->and(VerrouDeSortie::libelle(['type' => 'note']))->toBe('scellée : seule une note peut l\'ouvrir')
        ->and(VerrouDeSortie::libelle(['type' => 'pierre']))->toContain('pierre')
        ->and(VerrouDeSortie::libelle(['type' => 'condition']))->toContain('jet')
        ->and(VerrouDeSortie::libelle(['type' => 'inconnu']))->toBe('verrouillée');
});
