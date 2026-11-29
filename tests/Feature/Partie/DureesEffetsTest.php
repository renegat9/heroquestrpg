<?php

declare(strict_types=1);

use App\Engine\DureeEffet;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Quete;
use App\Models\Sort;
use App\Partie\EtatGroupe;
use App\Partie\MoteurSorts;
use Database\Seeders\ConditionSeeder;
use Database\Seeders\GabaritQueteSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\SortSeeder;
use Database\Seeders\TuileSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Vocabulaire des durées d'effet (reference/19_mots_cles_effets.md).
 *
 * La clé `duree` existait dans les données sans aucun lecteur : les buffs
 * expiraient — quand ils expiraient — sur leur CLÉ D'EFFET, pas sur leur durée.
 * D'où un +2 en défense PERMANENT (aucun chemin ne retirait un bonus de
 * défense) et une Potion de rage « un combat » consommée dès la première
 * attaque. Ces tests verrouillent le sens de chaque mot-clé.
 */
beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null, 'services.gemini.api_key' => null]);
    $this->seed([SortSeeder::class, ObjetSeeder::class, ConditionSeeder::class,
        MonstreSeeder::class, TuileSeeder::class, GabaritQueteSeeder::class, PiegeSeeder::class]);
});

/** Un héros isolé, sans quête : ces tests portent sur l'expiration, pas sur le tour. */
function herosPourDuree(): Personnage
{
    return creerHeros(connecterJoueur('alice'), creerGroupe(), 'Albrecht', 1);
}

/** Applique le buff d'une potion nommée et rend le personnage. */
function buffPotion(Personnage $heros, string $nomPotion): Personnage
{
    app(MoteurSorts::class)->appliquerBuffPotion($heros, Objet::where('nom', $nomPotion)->firstOrFail());

    return $heros->fresh();
}

/**
 * Pose un buff de durée `fin_du_combat`.
 *
 * ⚠ Passe par un SORT depuis le 2026-08-15 : la Potion de rage était le seul
 * objet à porter cette durée, et elle a quitté le catalogue avec le passage au
 * paquet officiel Hasbro — aucune des 15 potions des cartes ne dure « un
 * combat ». *Image double* est désormais le seul porteur du mot-clé, ce qui en
 * fait le bon témoin : si la durée cessait d'être lue, c'est lui qui casserait.
 */
function buffFinDeCombat(Personnage $heros): Personnage
{
    app(MoteurSorts::class)->appliquerBuff($heros, Sort::where('nom', 'Image double')->firstOrFail());

    return $heros->fresh();
}

/** Le buff « fin du combat » tient-il encore ? */
function tientEncore(Personnage $heros): bool
{
    return app(MoteurSorts::class)->aBuff($heros->fresh(), 'image_miroir');
}

function bonus(Personnage $heros, string $cle): int
{
    return app(MoteurSorts::class)->bonusDes($heros->fresh(), $cle);
}

it('nomme exactement sept mots-clés, et les distingue d\'un décompte de tours', function () {
    // Le septième est `plus_de_monstre_en_vue`, apporté par les deux potions
    // du Barbare des cartes officielles (« as long as there are monsters in
    // sight »). ⚠ Il ne se confond pas avec `fin_du_combat` : celui-ci
    // raisonne sur la quête entière, celui-là sur la LIGNE DE VUE du porteur.
    // Le huitième, `prochain_deplacement` (errata 2021 B4, 2026-10-01) : « the
    // next time they move » ne tombe pas à la fin d'un tour passé sans bouger.
    // Lot E4 : `fin_de_quete` (l'huile d'immunité à l'acide) s'ajoute aux huit mots-clés.
    expect(DureeEffet::toutes())->toHaveCount(9)
        ->and(DureeEffet::estMotCle('fin_de_quete'))->toBeTrue()
        ->and(DureeEffet::estMotCle('prochain_deplacement'))->toBeTrue()
        ->and(DureeEffet::estMotCle('plus_de_monstre_en_vue'))->toBeTrue()
        ->and(DureeEffet::estMotCle('prochaine_defense'))->toBeTrue()
        ->and(DureeEffet::estMotCle('un_combat'))->toBeFalse()   // ancienne orthographe
        ->and(DureeEffet::estMotCle(3))->toBeFalse()
        ->and(DureeEffet::tours(3))->toBe(3)
        ->and(DureeEffet::tours('ce_tour'))->toBe(0)
        ->and(DureeEffet::tours(null))->toBe(0);
});

it('n\'emploie que des durées connues dans TOUT le catalogue', function () {
    $valeurs = collect(Sort::all())->map(fn (Sort $s) => ($s->effet ?? [])['duree'] ?? null)
        ->merge(collect(Objet::all())->map(fn (Objet $o) => ($o->effet ?? [])['duree'] ?? null))
        ->filter()
        ->unique()
        ->values();

    foreach ($valeurs as $valeur) {
        // ⚠ `json_encode` et pas une interpolation : une durée peut être une
        // LISTE de déclencheurs depuis la carte *Courage* (2026-09-02), et le
        // message d'échec plantait alors en « Array to string conversion » —
        // le test tombait sur sa propre phrase au lieu d'accuser la donnée.
        expect(DureeEffet::estMotCle($valeur) || DureeEffet::tours($valeur) > 0)
            ->toBeTrue('Durée inconnue dans le catalogue : '.json_encode($valeur, JSON_UNESCAPED_UNICODE).'.');
    }
});

it('retire un buff « prochaine_attaque » quand le porteur attaque, pas avant', function () {
    $heros = herosPourDuree();
    buffPotion($heros, 'Potion de force');

    expect(bonus($heros, 'bonus_des_attaque'))->toBe(2);

    app(MoteurSorts::class)->expirerBuffs($heros, DureeEffet::PROCHAINE_DEFENSE);
    expect(bonus($heros, 'bonus_des_attaque'))->toBe(2, 'une défense ne dépense pas un buff d\'attaque');

    app(MoteurSorts::class)->expirerBuffs($heros, DureeEffet::PROCHAINE_ATTAQUE);
    expect(bonus($heros, 'bonus_des_attaque'))->toBe(0);
});

it('retire un buff « prochaine_defense » quand le porteur se défend — il n\'était JAMAIS retiré', function () {
    $heros = herosPourDuree();
    buffPotion($heros, 'Potion de défense');

    expect(bonus($heros, 'bonus_des_defense'))->toBe(2);

    // Le bug historique : attaquer ne doit rien changer…
    app(MoteurSorts::class)->expirerBuffs($heros, DureeEffet::PROCHAINE_ATTAQUE);
    expect(bonus($heros, 'bonus_des_defense'))->toBe(2);

    // …mais se défendre le dépense, ce qu'aucun chemin ne faisait avant.
    app(MoteurSorts::class)->expirerBuffs($heros, DureeEffet::PROCHAINE_DEFENSE);
    expect(bonus($heros, 'bonus_des_defense'))->toBe(0);
});

it('garde un buff « fin_du_combat » à travers les attaques, et le retire au dernier monstre', function () {
    $heros = buffFinDeCombat(herosPourDuree());

    expect(tientEncore($heros))->toBeTrue();

    // Le défaut d'origine : un effet annoncé « un combat » disparaissait dès la
    // première attaque, parce que l'expiration était accrochée à la CLÉ d'effet
    // et non à la durée.
    app(MoteurSorts::class)->expirerBuffs($heros, DureeEffet::PROCHAINE_ATTAQUE);
    expect(tientEncore($heros))->toBeTrue();

    app(MoteurSorts::class)->expirerBuffs($heros, DureeEffet::FIN_DU_COMBAT);
    expect(tientEncore($heros))->toBeFalse();
});

it('termine le combat quand les monstres ENGAGÉS tombent, pas quand le donjon est vidé', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);

    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();
    $quete = Quete::findOrFail($groupe->fresh()->quete_courante_id);

    buffFinDeCombat($hero);
    expect(tientEncore($hero))->toBeTrue();

    // Un seul monstre RÉVÉLÉ, les autres dormants derrière leurs portes.
    $monstres = $quete->instancesMonstres()->get();
    expect($monstres)->not->toBeEmpty();
    $engage = $monstres->first();
    $engage->update(['revele' => true, 'etat' => 'actif']);
    foreach ($monstres->skip(1) as $dormant) {
        $dormant->update(['revele' => false, 'etat' => 'actif']);
    }

    // Le combat continue tant que l'engagé tient : le buff reste.
    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertAccepted();
    expect(tientEncore($hero))->toBeTrue();

    // L'engagé tombe. Il RESTE des monstres actifs dans le donjon (dormants),
    // donc `donjon_nettoye` est faux — le combat, lui, est bel et bien fini.
    $engage->update(['etat' => 'vaincu', 'pv_body' => 0]);
    expect($quete->instancesMonstres()->where('etat', 'actif')->exists())->toBeTrue();

    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertAccepted();
    expect(tientEncore($hero))->toBeFalse();
});

it('retire « premier_degat_subi » au sang versé, pas au simple jet de défense', function () {
    $heros = herosPourDuree();
    app(MoteurSorts::class)->appliquerBuff($heros, Sort::where('nom', 'Peau de Pierre')->firstOrFail());

    // Texte officiel : 1 dé, jusqu'au PREMIER DÉGÂT SUBI.
    expect(bonus($heros, 'bonus_des_defense'))->toBe(1);

    // Une défense sans dégât ne le consomme pas…
    app(MoteurSorts::class)->expirerBuffs($heros, DureeEffet::PROCHAINE_DEFENSE);
    expect(bonus($heros, 'bonus_des_defense'))->toBe(1);

    // …et un SOIN non plus (les PV montent).
    $heros->update(['pv_body' => $heros->pv_body_max]);
    expect(bonus($heros, 'bonus_des_defense'))->toBe(1);

    // Seule une baisse réelle de PV le dépense — quelle qu'en soit la source,
    // puisque l'observateur est sur le modèle et non sur un chemin d'attaque.
    $heros->update(['pv_body' => $heros->pv_body - 1]);
    expect(bonus($heros, 'bonus_des_defense'))->toBe(0);
});

it('ne pose aucun compteur de tours pour une durée à mot-clé', function () {
    $heros = herosPourDuree();
    buffPotion($heros, 'Potion de force');

    $pivot = DB::table('personnage_conditions')->where('personnage_id', $heros->id)->first();

    // duree 0 = « pas de compteur », l'expiration passe par le déclencheur :
    // decrementerDurees() ne doit donc jamais l'emporter par erreur.
    expect((int) $pivot->duree)->toBe(0);
});

it('applique la MÊME autorité de durée aux buffs de SORT qu\'aux potions', function () {
    $heros = herosPourDuree();

    // Repéré en partie réelle : les buffs de sort passaient par un second
    // système, `dureeBuff()`, qui DEVINAIT la durée d'après la clé d'effet —
    // Traverser la Pierre portait `ce_tour` ET un compteur de 1 tour.
    foreach (['Peau de Pierre', 'Traverser la Pierre', 'Voile de Brume', 'Vent Véloce', 'Courage'] as $nom) {
        DB::table('personnage_conditions')->where('personnage_id', $heros->id)->delete();

        $sort = Sort::where('nom', $nom)->firstOrFail();
        app(MoteurSorts::class)->appliquerBuff($heros, $sort);

        $pivot = DB::table('personnage_conditions')->where('personnage_id', $heros->id)->first();

        // Tous ces sorts déclarent un MOT-CLÉ : aucun ne doit poser de compteur.
        expect(DureeEffet::estMotCle(($sort->effet)['duree'] ?? null))->toBeTrue("{$nom} : durée non mot-clé")
            ->and((int) $pivot->duree)->toBe(0, "{$nom} : compteur de tours parasite");
    }
});

it('expose le bonus des buffs dans l\'état, pour que le joueur le VOIE', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);

    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();

    $entite = fn () => collect(app(EtatGroupe::class)->payload($groupe->fresh())['entites'])
        ->firstWhere('id', $hero->id);

    expect($entite()['bonus_des_defense'])->toBe(0);

    // Peau de Pierre : le moteur ajoutait bien +1 au JET, mais rien ne le disait
    // au joueur — la fiche affichait le même chiffre avant et après (constaté en
    // partie réelle, 2026-08-06).
    app(MoteurSorts::class)->appliquerBuff($hero, Sort::where('nom', 'Peau de Pierre')->firstOrFail());

    expect($entite()['bonus_des_defense'])->toBe(1)
        ->and($entite()['bonus_des_attaque'])->toBe(0)
        // La BASE ne bouge pas : le bonus est temporaire, il s'affiche à part.
        ->and($entite()['des_defense'])->toBe((int) $hero->des_defense);
});

it('garde « prochain_deplacement » à un tour fini sans bouger, et le dépense au premier pas', function () {
    // Errata 2021 B4 (2026-10-01) — Vent Véloce et Potion de vitesse : « the
    // next time they move ». En `ce_tour`, un tour terminé sur place les
    // effaçait sans qu'ils aient servi.
    ['alice' => $alice, 'heros' => $heros, 'quete' => $quete, 'instance' => $gobelin, 'etatHeros' => $etat]
        = demarrerQueteAvecMonstre('Gobelin');
    $gobelin->update(['etat' => 'vaincu']);
    placerHerosSurAxeDegage($quete->fresh(), $etat);
    $etat->refresh();

    buffPotion($heros, 'Potion de vitesse');
    $sorts = app(MoteurSorts::class);

    // La fin de tour explicite expire `ce_tour` — et rien d'autre.
    $sorts->expirerBuffs($heros->fresh(), DureeEffet::CE_TOUR);
    expect($sorts->multiplicateurDeplacement($heros->fresh()))->toBe(2);

    // Une case libre à 3 pas sur un axe dégagé : hors de portée d'un jet de 2,
    // à portée du même jet doublé.
    $hx = (int) $etat->position_x;
    $hy = (int) $etat->position_y;
    $cible = null;
    foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
        if (caseQueteLibre($quete->fresh(), $hx + $dx, $hy + $dy)
            && caseQueteLibre($quete->fresh(), $hx + 2 * $dx, $hy + 2 * $dy)
            && caseQueteLibre($quete->fresh(), $hx + 3 * $dx, $hy + 3 * $dy)) {
            $cible = ['x' => $hx + 3 * $dx, 'y' => $hy + 3 * $dy];
            break;
        }
    }
    expect($cible)->not->toBeNull('aucun axe dégagé autour du héros — scénario invalide');

    $etat->update(['deplacement_tour' => 2, 'deplacement_restant' => null, 'a_deplace' => false]);

    $this->actingAs($alice, 'joueur')->postJson('/api/groupes/table-1/choix', [
        'option_id' => 'se_deplacer',
        'parametres' => $cible,
    ])->assertStatus(202);

    expect([(int) $etat->fresh()->position_x, (int) $etat->fresh()->position_y])->toBe([$cible['x'], $cible['y']])
        ->and($sorts->multiplicateurDeplacement($heros->fresh()))->toBe(1);
});
