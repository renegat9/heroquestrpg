# Contrat API & temps réel — prototype vertical

> Contrat partagé entre le serveur (Laravel) et le front (Vue). Toute évolution
> se fait ici d'abord. Réfs : doc 11 §4 (flux d'un tour), §7 (canaux).

## Authentification

Session Laravel (cookie) — **connexion par NOM seul** (jeu LAN entre amis, pas de
mot de passe). `POST /api/connexion` `{identifiant}` retrouve le joueur par son
identifiant, sinon par son pseudo (insensible à la casse) → `{joueur: {id, pseudo}}`.
Routes protégées par middleware `auth` sauf connexion.

## Endpoints

| Méthode | Route | Corps | Réponse |
|---|---|---|---|
| POST | /api/connexion | {identifiant} | {joueur} (nom seul, sans mot de passe) |
| GET | /api/guide | — | **PUBLIC** — compendium de référence : {classes (chacune avec **`depart: {arme, pieces[], des_attaque, des_defense}`** — l'attaque et la défense **avec l'équipement de départ**, décidées par le serveur (`EquipementDepart::valeurs()`, mêmes règles que `recalculerCombat()`), à côté des `des_attaque`/`des_defense` de base à mains nues, 2026-09-24), competences (chacune avec **`cout`**, 2026-10-22 : 1 point, 2 pour le pouvoir final, 0 pour une capacité de carte — §« Le pouvoir final et le `cout` »), monstres (chacun avec **`boite`/`boite_libelle`**, 2026-10-09 ; `boite` reste la boîte d'ORIGINE, et `boite_libelle` nomme TOUTES les boîtes où la fiche est imprimée, séparées par « · » — l'Archer elfe et le Guerrier elfe : « The Mage of the Mirror · Rise of the Dread Moon », 2026-10-15, `monstres.boites_partagees`), objets (chacun avec **`avantages: string[]`** — ce que fait la pièce, traduit par le serveur via `MotsClesEquipement::avantages()`, le même texte que le sac ; le front ne retraduit plus la clé ; **`prix_base` est `null` pour un objet HORS MARCHÉ**, 2026-10-16 — parchemin, carte de trésor sans prix, potion de soin : `PhaseMarche::estHorsMarche()`, le prédicat de l'étal. Un prix qu'aucune transaction n'utilise n'est pas publié, et le front n'en affiche aucun), sorts, pieges, **mobiliers** (`{nom, largeur, hauteur, bloque_vue, fouillable, difficulte_destruction, pv_body, defense_dice, attaquable, detruit_par_action, boite_libelle}`) — `detruit_par_action` (2026-10-09) : le **Cocon** de Jungles of Delthrak, détruit par une action d'un héros adjacent, sans jet, décidé par le serveur depuis `effet.detruit_par_action` —, **terrains** (`[{nom, cout_deplacement, avantages: string[], boite, boite_libelle}]`, 2026-10-09 : ce que chaque tuile FAIT, en phrases, traduit par le serveur via `MotsClesTerrain::avantages()` ; une tuile qui ne produit rien dit « sans effet à ce jour » ; une clé non implémentée ne produit aucune phrase), **themes** (`[{cle, libelle}]` = `DemarreurQuete::BOITES_THEMATIQUES`), **cartes**} (catalogues seedés, autres effets bruts mis en forme côté front). `cartes` = les **trois** paquets sources (`config/cartes.php`, **69 cartes** : `equipement` 20 + `potions` 15, photos du matériel officiel Hasbro, + `artefacts` 34) : `{cle, libelle, source, url, cartes: [{carte, nom, paquet, porte, texte, manque, image_url}]}` — `image_url` (2026-10-16) : l'illustration d'une carte de **Dread**, emblème compris, `null` hors de ce paquet (§« Sorts de Dread illustrés ») — provenance de chaque pièce ET liste des cartes du plateau **pas encore jouables**, chacune avec la mécanique qui lui manque. Page /guide, ouverte depuis l'accueil sans compte. |
| POST | /api/deconnexion | — | 204 |
| GET | /api/moi | — | {joueur, personnages: [...], boites_bestiaire: [{id, libelle, ambiance, boss, sous_boss, base}], longueurs_campagne: [{id, libelle, quetes}]} |
| POST | /api/groupes | {nom, theme, longueur, ton, bestiaire_boites?} | {groupe} + dispatch squelette — `bestiaire_boites` : voir §Bestiaire automatique ou manuel ; `longueur` ∈ les `id` de `longueurs_campagne` |
| POST | /api/groupes/{identifiant}/joueurs | {personnage_id} ou {nom, classe} | {personnage} (rejoint le groupe) |
| GET | /api/groupes/{identifiant}/etat | — | **EtatGroupe** (voir ci-dessous) |
| POST | /api/groupes/{identifiant}/quetes | — | {quete} — démarre la quête suivante (assemble carte, spawn monstres, initiative) |
| PUT | /api/groupes/{identifiant}/ordre | {ordre:[personnage_id,…]} | réordonne l'ordre du tour (ordre_initiative) — **HUB seulement**, permutation exacte des héros actifs, **membre OU table** ; rediffuse `.prets.maj` réordonné |
| POST | /api/groupes/{identifiant}/choix | {option_id, parametres?} | 202 — le moteur résout, l'état et la narration arrivent par Reverb |
| POST | /api/groupes/{identifiant}/deplacement/apercu | {x, y} | {atteignable, raison?, chemin: [{x,y}], cout, restant, restant_apres, pieges: [{x,y,nom,etat}], traverse_roche} — **le trajet EXACT** que le héros parcourrait, AVANT de valider (voir §Aperçu du trajet) ; pendant le tour d'un ALLIÉ (menu porteur de `allie_id`), le trajet DE L'ALLIÉ, même forme, `pieges: []` (2026-10-17, §Un allié est joué par SON JOUEUR) |
| GET | /api/groupes/{identifiant}/menu | — | {menu, personnage_id, allie_id} \| {menu: null} — rattrapage du menu courant (régénéré si c'est le tour du héros, OU de l'allié qu'il contrôle — chantier 3a, `allie_id` alors non-null). **Même point de passage que `POST choix` et `POST deplacement/apercu`** (`App\Partie\MenuCourant`, 2026-10-09) : le menu rendu ici est exactement celui que le choix acceptera. Un menu calculé AVANT le tour du héros (cache `au_tour` à `false`) est recalculé à son tour : il n'avait pas lancé le dé de déplacement, et ses `destinations` s'arrêtaient à la portée de base (2026-10-10). **Au hub** (phase ≠ `quete`), la réponse est TOUJOURS `{menu: null}` : aucun menu de quête n'existe hors quête. Un menu resté en cache (celui de la quête qui vient de finir) n'est jamais servi, il est jeté à la lecture (`MenuCourant::pour()`, 2026-10-17). `POST choix` et `POST deplacement/apercu` y répondent 422 (`option_id` : « Aucun menu de quête au hub — le groupe se prépare entre deux quêtes. »). Le filet « Terminer le tour » (`GenererMenu::failed()`) ne publie QU'EN quête : au hub, il ne publie rien. |

**Fenêtre de régénération (2026-10-09).** Après une résolution, le menu consommé
n'est plus en cache le temps que le job `GenererMenu` le recalcule (une à deux
secondes sur la file `temps-reel`). Pendant cette fenêtre, `choix` et
`deplacement/apercu` ne refusent PLUS un choix légal : si c'est le tour du héros (ou
de l'allié qu'il contrôle) et que son menu manque, le serveur le recalcule sur place
depuis l'état déjà committé, puis valide le choix contre CE menu. Un menu en cache
qui ne désigne pas l'acteur qui a la main est jeté — jamais servi, jamais accepté.
Refus faute de menu jouable, deux messages (422, `option_id`) : « Le menu se met à
jour — réessaie dans un instant. » quand c'est le tour du joueur et que la
régénération n'a rien rendu ; « Aucun menu en attente pour ce joueur — attendez la
proposition du MJ. » quand ce n'est pas son tour. En arène, quand un coéquipier a
ENTAMÉ son activation et tient seul la main (activation alternée), le refus le nomme
(2026-11-12) : « {nom} a pris la main : attends la fin de son activation. » — `{nom}`
est le nom du HÉROS (ou de l'allié) qui a entamé, pas le pseudo de son joueur.

**Après toute réponse à une réaction** (`POST /reaction`, acceptée OU refusée,
2026-11-12) : les menus du groupe sont relancés comme après un choix
(`GenererMenu::relancerApresResolution()`) — une réaction change le plateau (tuile de
trophée défaussée, PV rendus, riposte ; un défi refusé fait frapper la bête). Un héros
qui venait d'accepter un Bouclier blanc se voyait encore offrir l'élan avec la tuile
défaussée (422). Exception : la reprise d'une attaque suspendue (Vision du futur sur un
jet d'ATTAQUE, crâne de trophée) passe par `ExecutionChoix`, qui relance déjà les menus ;
une reprise qui échoue garde son menu à dessein.

## EtatGroupe (GET etat + broadcast `.groupe.etat`)

```json
{
  "groupe": {"identifiant": "...", "nom": "...", "phase": "hub|quete", "or": 0, "etat": "en_cours",
             "theme": "Cryptes maudites sous la cité|null",
             "theme_bestiaire": "horreur_des_glaces|null", "theme_bestiaire_libelle": "The Frozen Horror",
             "bestiaire_mode": "manuel|mj|tirage|auto", "bestiaire_boites": ["horreur_des_glaces"],
             "prets": [{"personnage_id": 1, "pret": false}],
             "mercenaires": [{"id": 3, "mercenaire_id": 2, "nom": "...", "type": "archer",
                              "animal": false, "offert": false, "pv_body": 1, "pv_body_max": 1}],
             "compagnon_offert": {"nb_heros": 2, "seuil": 4, "consigne": "Le groupe compte 2 héros (moins de 4) : un compagnon animal vous est offert, gratuitement, pour toute la campagne. Un seul choix, une seule fois — le joueur qui le prend le mène.",
                                  "animaux": [{"mercenaire_id": 6, "nom": "Loup", "type": "compagnon", "deplacement": 10, "attaque": 3, "defense": 2, "pv_body": 5, "description": "…", "image_url": "…|null"}]},
             "gardien": true,
             "depart_possible": true, "depart_motif": null,
             "mercenaires_entretien": {"action": "mercenaire_entretien", "quete_id": 7, "cout_par_mercenaire": 10,
                                       "cout_total": 20, "or_restant": 480,
                                       "payes": [{"id": 3, "nom": "Fauchard"}], "partis": [],
                                       "sequence": 101} ,
             "faveur_hopekins": {"action": "faveur_hopekins", "quete_id": 7, "faveur": "deadeye",
                                 "faveur_libelle": "Deadeye", "faveur_effet": "Les figures ne bloquent pas votre ligne de vue…",
                                 "detail": "null pour une compétence ; sinon ce que la faveur a fait ou ce qui reste à faire",
                                 "personnage_id": 1, "personnage": "Albrecht", "sequence": 102} ,
             "hopekins": {"quete_id": 7,
                          "visites": [{"personnage_id": 1, "personnage": "Albrecht", "lieu": "dewdrop_inn",
                                       "libelle": "Dewdrop Inn", "effet": "+2 PV de Body maximum…",
                                       "detail": "Albrecht passe à 10 PV de Body maximum."},
                                      {"personnage_id": 2, "personnage": "Brynn", "lieu": null,
                                       "libelle": null, "effet": null, "detail": "Brynn ne visite aucun lieu."}],
                          "en_attente": [{"personnage_id": 3, "personnage": "Cara"}]} ,
             "prologue": {"texte": "prémisse...", "url": "/audio/.../...wav|null",
                          "menace": {"nom": "...", "description": "..."}, "auto": true}},
  "quete": {"id": 1, "titre": "...", "type_jalon": "normale", "etat": "en_cours",
            "objectif": "atteindre_et_recuperer|vaincre_sous_boss|vaincre_boss_final|quitter_donjon|secourir|detruire_element|null",
            "objectif_libelle": "phrase sans vocabulaire de jeu | null",
            "objectif_accompli": true,
            "objectif_majeur": false,
            "sortie": {"ouverte": true, "salle_depart_requise": true, "rassemble": false,
                       "absents": ["Oriane", "Tamsin"],
                       "consigne": "Rejoignez la salle de départ pour quitter le donjon — il manque : Oriane, Tamsin.|null"},
            "effets_globaux": [{"source": "Gruulob, Sorcier Gobelin Corrompu", "titre": "Les gobelins de Gruulob",
                                "texte": "Effet en jeu — Les gobelins de Gruulob : tous les gobelins de cette quête lancent 1 dé d'attaque de plus."}],
            "image_url": "/img/.../....webp|null"} ,
  "carte": {"largeur": 12, "hauteur": 10, "cases": [["m","s","b"]],
            "escalier": {"x": 2, "y": 2, "l": 2, "h": 2, "symbole_url": "/images/livrets/escalier/escalier.webp|null"},
            "portes": [{"x": 4, "y": 3, "cote": "e|s", "etat": "fermee|ouverte|verrouillee|secrete",
                        "embrasure": {"x": 5, "y": 3}, "verrou": "cle|monstres_vaincus|levier",
                        "habillage": "miroir|null",
                        "symbole_url": "/images/livrets/portes/fermee.webp|null", "symbole_rotation": "0|90"}]},
  "entites": [
    {"type": "heros", "id": 1, "nom": "...", "classe": "nain", "x": 2, "y": 3,
     "pilote_joueur_id": 2, "pv_body": 6, "pv_body_max": 8, "pv_mind": 4, "pv_mind_max": 4, "tombe": false, "en_choc": false,
     "captif_porte": {"id": 5, "nom": "Le Prospecteur", "image_url": "/images/..."} ,
     "faveurs": [{"cle": "deadeye", "libelle": "Deadeye", "effet": "Les figures (héros et monstres) ne bloquent pas votre ligne de vue…"}],
     "...": "ou null — mode ESCORTÉ de la mission « secourir », voir ci-dessous"},
    {"type": "monstre", "id": 9, "nom": "<habillage IA ou nom_base>", "nom_base": "<type catalogue>", "x": 5, "y": 4,
     "pv_body": 2, "pv_body_max": 2, "etat": "actif", "symbole_url": "/images/livrets/monstres/<cle>.webp|null",
     "symbole_forme": "ovale|tuile|rond|null", "symbole_rotation": "0|90"},
    {"type": "captif", "id": 3, "nom": "Gothar", "x": 7, "y": 4,
     "pv_body": 2, "pv_body_max": 2, "image_url": "/images/..."}
  ],
  "initiative": [{"entite": "heros|allie|monstre", "id": 1, "nom": "...", "a_joue": false, "tombe": false, "image_url": "/images/..."}],
  "narration": "dernier texte du MJ",
  "narration_sequence": 42,
  "mj_reflechit": false
}
```

**Objectif de quête.** `objectif_libelle` dit *où aller* sans vocabulaire de
jeu ; `objectif_accompli` dit *si on y est* — c'est le **verdict du moteur**,
celui-là même qui ouvre `quitter_donjon` et déclenche la montée de niveau, et un
client ne doit jamais le recalculer. `null` (les deux) quand le gabarit ne
déclare aucun objectif : on n'annonce pas « accompli » là où rien n'était
demandé. `objectif_majeur` marque une quête **ordinaire** qui fait monter d'un
niveau si son objectif est accompli (doc 01 §5, troisième déclencheur) — un
jalon, lui, s'annonce déjà par son boss.

**Effets globaux de quête** (2026-10-09, René — livret *Jungles of Delthrak*
q. 8, p. 27, note A : « All Goblins in this quest are elite warriors dedicated to
Gruulob and roll 1 additional Attack die »). `quete.effets_globaux` liste les
effets qu'un monstre de la quête fait peser sur TOUTE la quête : `[]` quand il
n'y en a aucun. Chaque entrée `{source, titre, texte}` est DÉCIDÉE par le serveur
(`EffetsGlobauxQuete`) : `source` est le nom de catalogue du monstre qui le porte,
`texte` la phrase affichée (« Effet en jeu — … »). Le client ne recompose ni ne
traduit rien ; il rend `texte` dans l'en-tête de la table et de la manette, à
côté de l'objectif. La liste est **figée au démarrage** (colonne
`quetes.effets_globaux`, reprise par le snapshot `debut_quete` comme
`salle_artefact`) : elle reste publiée jusqu'à la fin de la quête, même quand sa
source tombe (« in this quest »). À l'ouverture, la même phrase part au **journal**
(entrée `combat` portant `effets_globaux_annonces: [{type: "effet_global_quete",
texte, ton: "info"}]`, lue par `JournalCombat::ligneType()`) et donc sur
`.combat.journal`. Un effet ne s'établit qu'au démarrage : une source posée EN COURS
de quête n'en produit pas (aucune ne le fait aujourd'hui). Une quête ouverte AVANT
cette colonne (`effets_globaux` NULL) lit la liste sur sa roster, sans annonce.

**Objectif `detruire_element`** (2026-10-09, René — la quête finale de
*Wizards of Morcar* se gagne en **détruisant le Haut Autel**, G1504 p. 39).
Type générique « détruire un élément de la carte » : l'élément visé est un meuble
attaquable de `carte.grille.mobilier[]` désigné par la clé **`objectif: true`**
de son entrée (état durable, en base — jamais en cache). `quete.objectif`
vaut alors `"detruire_element"` **quelle que soit la valeur de
`gabarit.structure.objectif`** (la désignation est portée par la CARTE, posée à
l'assemblage ; une carte sans élément désigné — campagne en cours — garde
l'objectif de son gabarit, repli écrit). `objectif_libelle` : « Détruire :
Haut Autel. » ; `objectif_accompli` : l'élément désigné est détruit. Pas de
champ de plus : la bannière lit le libellé et le verdict, comme pour tout
objectif. **Victoire immédiate** : le coup qui détruit l'élément termine la quête
(voir §Attaquer un meuble) — pas de vote de sortie, pas d'escalier. Tant que
l'élément tient, `quitter_donjon` n'est **pas** ouvert par « donjon vidé » (seul
l'objectif ouvre la sortie, le livret ne connaît pas d'autre victoire) ;
`battre_en_retraite` reste sans condition.

**Deux thèmes, deux natures** (2026-09-24) : `groupe.theme` est le thème
NARRATIF libre saisi à la création (« crypte »…), déjà un texte humain —
jamais un identifiant à traduire, `null` tant qu'aucun n'a été donné.
`groupe.theme_bestiaire` est la boîte d'extension qui fournit le bestiaire
(`groupes.theme_bestiaire`), FIGÉE pour toute la campagne dès la première
quête et **jamais** `null` dans ce payload — `EtatGroupe` passe toujours par
`DemarreurQuete::themeBestiaireDuGroupe()`, qui retombe sur le calcul
historique tant que la colonne n'a pas encore été écrite, plutôt que
d'exposer le `null` brut d'une campagne antérieure à cette colonne.
`theme_bestiaire_libelle` est son libellé lisible, **déjà décidé côté
serveur** (`DemarreurQuete::LIBELLES_BOITES`) : le client n'a jamais à
traduire un identifiant de boîte, même règle que `objectif_libelle`.

### Bestiaire automatique ou manuel (René, 2026-09-28)

« J'aimerais une option automatique (comme actuellement) ou manuelle
(sélection possible d'une ou plusieurs extensions, et si aucune sélection,
système de base seulement). » Choisi **à la création du groupe**, figé pour la
campagne.

- **Automatique** — `bestiaire_boites` absent ou `null` au `POST /api/groupes`.
  **Depuis le 2026-11-05** (René : « donner la liste et une description des
  extensions à l'agent IA afin qu'il choisisse des extensions selon le prompt
  donné, et si le prompt est trop vague, choisir 1, 2 ou 3 extensions au hasard
  selon la longueur de la campagne ») :
  1. À la création, le serveur **tire** les boîtes au hasard dans
     `DemarreurQuete::BOITES_THEMATIQUES`, selon la longueur : 1 (`tres_courte`,
     `courte`), 2 (`normale`), 3 (`longue`, `tres_longue`). Écrites tout de
     suite (`groupes.boites_bestiaire`, `groupes.origine_boites = tirage`) : la
     campagne est jouable sans attendre l'IA, et sans clé API.
  2. Le squelette de campagne (`GenererSqueletteCampagne`) reçoit la liste des
     boîtes avec leur description et ce tirage. Le MJ IA rend dans `extensions`
     de 1 à 3 boîtes que le thème évoque clairement, ou une liste VIDE si le
     thème est trop vague. Une liste non vide **remplace** le tirage
     (`origine_boites = mj`), à une condition : aucune quête du groupe n'a
     encore démarré. Sinon le tirage reste, et la prémisse a été écrite pour lui.
  3. Les boîtes ainsi choisies sont un **filtre**, exactement comme en manuel
     (ci-dessous) : jeu de base, nos créatures et ces boîtes, rien d'autre.
  ⚠ Les campagnes créées AVANT le 2026-11-05 (`boites_bestiaire` `null`) gardent
  le comportement historique : une boîte tirée par rotation à la première quête
  (`groupes.theme_bestiaire`), une **préférence** (boss final et quelques
  « forts ») sur le bestiaire commun, jamais un filtre. Rien ne les convertit.
- **Manuel** — `bestiaire_boites` est une liste (vide comprise) d'identifiants
  de `DemarreurQuete::BOITES_THEMATIQUES` ; toute autre valeur → 422. C'est un
  **filtre** : n'apparaissent que les créatures du jeu de base (`boite =
  base`), les nôtres (`boite = null` — Troll, Champion, Seigneur, sorciers
  nommés : sans eux le jeu de base n'a ni sous-boss ni boss) et celles des
  boîtes cochées — rencontres, boss, monstre errant compris. Parmi elles, les
  boîtes cochées gardent la **préférence** pour le boss et les forts. **Aucune
  case cochée = HeroQuest Game System seul.** Terrain, équipement de glace et
  artefacts « boîtés » suivent les boîtes cochées.
  ⚠ L'invocation et la ponte (Dread, *spawn*) gardent la créature nommée sur
  la carte du lanceur : le lanceur n'est là que si sa boîte l'est.
- `GET /api/moi` publie `boites_bestiaire: [{id, libelle, ambiance, boss,
  sous_boss, base}]` — les boîtes proposables, libellés **décidés côté serveur**
  (noms officiels). **Depuis le 2026-11-05**, chacune porte aussi son résumé :
  `ambiance` (une phrase) et les noms de ses créatures par palier (`boss`,
  `sous_boss`, `base`, listes de chaînes, éventuellement vides) — les fiches
  mêmes que lit le MJ IA et qu'imprime le livret (`CatalogueExtensions::fiches()`).
  Le formulaire de création les montre derrière un bouton ⓘ par extension.
- **Les longueurs de campagne aussi (2026-11-05)** : `GET /api/moi` publie
  `longueurs_campagne: [{id, libelle, quetes}]`, les CINQ longueurs du doc 05 dans
  l'ordre (`tres_courte` « Très courte » « 1 quête » … `tres_longue` « Très longue »
  « 17 à 20 quêtes »), tirées de `GroupeController::QUETES_PAR_LONGUEUR`, la liste
  même que valide `POST /groupes`. Le formulaire de création les affiche telles
  quelles : il en écrivait trois en dur, et les deux autres manquaient depuis le début.
- `EtatGroupe.groupe` : `bestiaire_mode` — `manuel` (cochées par les joueurs),
  `mj` (choisies par le MJ IA selon le thème), `tirage` (tirées au hasard,
  thème trop vague ou IA indisponible), `auto` (campagne d'avant le 2026-11-05,
  rotation historique) ; `bestiaire_boites` (la sélection ; en `auto`, la boîte
  tirée, ou `[]` avant la première quête) ; `theme_bestiaire` (la boîte tirée en
  `auto`, **`null` dans les trois autres modes**) et `theme_bestiaire_libelle`,
  toujours présent : hors `auto`, « HeroQuest Game System » suivi des boîtes
  (« HeroQuest Game System + Jungles of Delthrak »).
  `App\Partie\BestiaireGroupe` est le point de passage unique.

`groupe.ambiance` — scène sonore **décidée par le serveur**
(`EtatGroupe::sceneAmbiance()`), la table ne fait que jouer la piste :
`exploration` | `combat` | `boss` en quête (monstres révélés vivants ; un
boss ou sous-boss révélé l'emporte), `hub` | `victoire` (boss final vaincu) |
`defaite` (dernière quête échouée) au hub.

`groupe.prets`, `groupe.pilotes_possibles` et `groupe.mercenaires` ne sont présents **qu'en phase hub**
(statuts « prêt » des héros actifs ; joueurs à qui confier un héros ; alliés déjà recrutés — voir §Alliés).
`quete`/`carte`/`entites`/`initiative` sont `null`/`[]` en phase hub —
**sauf après un TPK** : tant que la dernière quête est `echouee` (ni reprise,
ni nouvelle quête), elle reste exposée (avec sa carte et ses entités) pour le
bandeau « recharger / abandonner » de la table et l'écran d'attente de la
manette, qui testent `quete.etat === "echouee"`.
**Révélation par salle** : les monstres d'une salle restent DORMANTS (absents de
`entites` et `initiative`, ne jouent pas) tant que la salle n'a pas été découverte
par un héros. À la première entrée dans une salle (déplacement ou sort *Traverser
la Pierre*), ses monstres sont révélés et le MJ décrit la salle (narration). Un
piège déclenché par un déplacement est lui aussi décrit (narration `piege_declenche`).
`groupe.prologue` (hub uniquement) porte la prémisse de campagne + la menace pour
l'écran de prologue de la table ; `auto` est vrai tant qu'aucune quête n'a eu lieu
(ouverture automatique au lancement). `url` = vraie voix de narrateur si générée,
sinon `null` → lecture Web Speech. Absent si aucun squelette de campagne.

**Les alliés figurent dans l'initiative** (René, 2026-10-01 : « ne devrait-on
pas voir les alliés dans la barre d'initiative ») : l'ordre publié suit l'ordre
RÉEL du round — héros (un par un), puis **alliés** posés (`entite: "allie"`,
`id` = `groupe_mercenaires.id`, jouent en bloc, `a_joue: false`), puis
monstres révélés. Ils jouaient déjà là (`ResolveurTour::jouerFinDeRound()` :
`phaseAllies()` avant `phaseMonstres()`), mais la barre ne les montrait jamais.

`initiative[].image_url` (René, 2026-10-01 : « afficher le portrait des unités
avec leur nom en dessous ») : le MÊME portrait que la figurine de la carte —
`urlHeros()`, `urlMercenaire()`, `urlMonstre()` (portrait habillé de
l'instance, sinon catalogue, sinon emblème) — jamais `null`. La barre de la
table et celle de la manette affichent le portrait, le nom en dessous.

`initiative[].tombe` (héros uniquement ; toujours `false` pour un monstre) :
un héros **tombé** est SAUTÉ par le moteur (`verifierInitiative`) — l'acteur
courant côté client est le premier de l'ordre avec `a_joue=false` **et**
`tombe=false`, jamais un héros à terre (sa manette affiche « à terre »,
pas un menu).

`narration_sequence` = numéro de séquence (journal) de la dernière narration —
**anti-inversion** : plusieurs narrations partent en jobs asynchrones de durées
différentes (cérémonie de lancement instantanée, narration IA sur file lente…) ;
rien ne garantit qu'elles arrivent dans l'ordre où elles ont été déclenchées. Le
client (store `setNarration`) ignore toute narration (`.narration.diffusee` comme
`EtatGroupe.narration`) dont la `sequence` est ≤ à la dernière déjà affichée,
plutôt que d'inverser l'ordre perçu (ex. narration de la quête suivante entendue
avant celle du coup fatal qui a provoqué le TPK).

## Canaux Reverb (préfixe d'événement = broadcastAs)

| Canal | Événement | Payload | Écouté par |
|---|---|---|---|
| `groupe.{identifiant}` (private) | `.narration.diffusee` | {texte, ambiance?, quete_id?, url?, sequence?} | table (joue `url` = vraie voix de narrateur si présente, sinon lit `texte` en Web Speech) — `sequence` ignorée si ≤ à la dernière affichée (anti-inversion) |
| `groupe.{identifiant}` | `.bark.diffuse` | {profil, evenement: "attaque\|touche\|rate\|mort", nom, texte?, url?} | table (joue `url` si présente, sinon lit `texte` en TTS) |
| `joueur.{id}` (privé) | `.reaction.proposee` | {groupe, reaction: {personnage_id, sort, description, source, degats, expire_dans}} | **manette du joueur concerné** — réaction HORS TOUR (Dark Wings, Twisting Torrent) proposée pendant la phase des monstres. Voir §Réactions hors tour |
| `groupe.{identifiant}` | `.combat.journal` | {lignes: [{texte, ton, des?}], sequence} | **manettes** — fil mécanique du tour (attaques, dégâts, chutes, tour des monstres/alliés, résultat de fouille) dérivé du résultat moteur, **aucun LLM** : comble le « combat instantané » où seule la table avait un retour (barks). `ton` ∈ `degats\|mort\|subit\|chute\|pare\|succes\|echec\|info\|talent` (`talent` : voir §« Un talent qui s'active tout seul se VOIT ») ; `sequence` (max `Evenement.sequence`) sert de garde-fou anti-rediffusion ; lot ignoré si `sequence` ≤ au dernier appliqué. **`des`** (optionnel) porte le JET qui a produit la ligne — `{atk[], def[], touchante, defensive, attaquant, defenseur, touches, boucliers}` — et sert d'HISTORIQUE : le fil garde ses jets, y compris **ceux des monstres** (l'overlay de la manette ne révélait que sa propre action, 3 s). ⚠ `touchante`/`defensive` sont la **face gagnante de chaque volée**, publiée par le moteur et jamais redéduite côté client : un bouclier blanc pare pour un héros et **rien** pour un monstre, un crâne touche **sauf** contre un éthéré (`bouclier_noir`). Absent quand aucun dé n'a été lancé (dégâts fixes). ⚠ **Depuis le 2026-09-24, un jet peut être UNILATÉRAL** — un dé rouge de résistance, un jet de Mind, un piège de sol : SEULE la cible (ou le piège) lance, `atk`/`def` ne porte alors qu'UNE volée. `touchante`/`defensive` valent soit une face unique (`'crane'` — Mind, piège), soit un **ENSEMBLE** de faces gagnantes (`[5, 6]` — dé rouge, chaque 5 OU 6 compte) : le client compare une face à cet ensemble, il ne choisit jamais lequel gagne. Deux champs optionnels, `libelle_atk`/`libelle_def` (défaut `attaque`/`défend`), renomment le verbe de la ligne quand ce n'est pas une attaque (`résiste`) — décidés par le même formateur, jamais par le composant de dés. Point de passage unique des trois formes : `JournalCombat::desJetUnilateral()`, lu aussi par `SceneDeTable` pour `.table.scene` |
| `groupe.{identifiant}` | `.table.scene` | {sequence, genre, titre, sous_titre?, acteurs: [{role, nom, image_url, pv?}], jet?, deplacement?, figure?, objets: [{nom, image_url, detail?}], issue: {ton, libelle}} | **écran de table SEUL** — la SCÈNE illustrée de l'événement qui vient d'être résolu : portraits de l'attaquant et du défendeur, volée de dés, objet trouvé, piège déclenché, contenu d'une salle révélée. Émise en synchrone par le résolveur depuis le **même résultat moteur** que `.combat.journal`, sans LLM. ⚠ Le journal APLATIT ce résultat en texte : les identités y meurent, donc aucune image ne peut plus y être résolue — d'où un événement PARALLÈLE plutôt qu'une ligne enrichie (une ligne de journal est un résumé destiné à défiler, lu aussi par les manettes). `genre` ∈ `attaque\|jet\|piege\|fouille\|salle\|sort\|chute\|objet\|deplacement\|reaction\|fardeau` (`SceneDeTable::GENRES`, testé dans les deux sens). **`fardeau`** (2026-10-29, Talisman du Savoir maudit) : le jet AUTOMATIQUE du début de tour du porteur (`MoteurFardeau`, décidé au menu du porteur — donc diffusé HORS résolution, sans `resultat` ; `TamponAnnonces` pour le fil, `SceneTable` pour la table). `jet` est nul (dés rouges publiés en nombres), `issue.ton` vaut `echec` si le total est sous le Mind du porteur (1 PV de Body perdu), `succes` sinon. Le genre `piege` couvre aussi l'**ESQUIVE** d'un piège (lianes esquivées sur un bouclier, `piege_esquive` — 2026-10-15) : titre « {piège} esquivé », le dé du piège sur `jet`, `issue: {ton: "succes", libelle: "{héros} esquive — aucun dégât"}` ; aucun champ ni genre neuf. `issue.ton` ∈ `degats\|mort\|tresor\|echec\|info\|succes`. Elle part pour `pieges_esquives[]` d'un déplacement, pour un `declenchement` esquivé (désamorçage, franchissement raté) et pour une action `piege_esquive` seule — les mêmes clés que le fil (`JournalCombat::piegesCroises()`). **`deplacement`** (2026-09-16) annonce le **début du tour d'un héros** : son portrait et le jet de déplacement **du tour**, `deplacement: {des: [int], calcul, de_annule, de_annule_par, sans_menace}` — `des` les faces réellement tombées (deux avec les Bottes elfiques), `calcul` la phrase DÉCIDÉE par le serveur (« 5 + 4 = 9 cases », dé annulé par l'armure, Raquettes, Vent Véloce et potion compris), identique à la `portee` de l'option `se_deplacer`. `de_annule`/`de_annule_par` (2026-09-24, voir §« L'Armure de plates FAIT PERDRE LE DÉ » plus bas) sont ce qui laisse la table barrer le dé d'un ✕ — `de_annule_par` vaut `null` dès que le dé compte. `sans_menace` (2026-09-30, voir §« Unthreatened Movement » plus bas) dit que le dé **comptait 4 sans être lancé**, faute de monstre actif révélé sur le plateau. ⚠ Cette phrase a porté `malus`/`malus_source` quelques heures, le temps que René tranche que la plate retire le dé entier plutôt que deux cases : si un lecteur les cherche encore, il cherche une forme abandonnée. `deplacement` vaut `null` sur tous les autres genres, comme `jet` hors d'un coup. ⚠ Le dé est lancé **au tour du héros**, plus au début du round pour tous : c'est ce qui fait partir la scène au bon moment, et une fois seulement — la garde est la colonne `deplacement_tour`, pas un cache. ⚠ **Toutes les `image_url` sont RÉSOLUES CÔTÉ SERVEUR** (`BibliothequeImages`, repli jusqu'à l'emblème SVG) : jamais un identifiant que le client devrait joindre, jamais un cadre vide — les scènes marchent sans clé d'IA. `jet` reprend exactement la forme de `des` ci-dessus. `sequence` est **le même compteur que le journal** (anti-inversion) ; ⚠ elle ne passe PAS par le garde de `.narration.diffusee`, qui choisit un texte de bandeau et n'a pas à décider si une image s'affiche. **`figure`** (`heros:{id}`\|`monstre:{id}`, même clé que les `mouvements` de l'état, sinon `null`) veut dire **« cette figurine vient de marcher : attends la fin de son trajet »** — publiée SEULEMENT si elle a marché dans la même résolution (`ResolveurTour::figuresEnMarche()`). La table n'affiche la scène qu'une fois ce trajet joué, et garde l'ordre d'arrivée (la tête de file bloque les suivantes) : le coup d'un monstre ne s'affiche plus pendant qu'il marche encore vers sa cible. ⚠ Elle attend le trajet **même s'il n'est pas encore arrivé** (3 s au plus) : la scène, petit message, précède couramment l'état qui porte les trajets, gros message publié par l'autre worker — mesuré, 756 ms d'avance. **`reaction`** (2026-09-17) : la réaction hors tour ACCEPTÉE depuis une manette (`POST reaction`), souvent pendant le tour d'un monstre, qui ne s'arrête pas pendant que le joueur réfléchit — portraits de celui qui réagit et de celui qu'il protège, l'artefact et son dé de perte le cas échéant ; une riposte (*Représailles*) réutilise la scène d'`attaque`, nom de la réaction en sous-titre. ⚠ La scène ne retarde JAMAIS l'offre de réaction : celle-ci part sur `joueur.{id}` à l'instant de l'attaque, avec son compte à rebours. ⚠ L'écran de table les **enchaîne dans l'ordre d'arrivée** (une file, et non plus une seule place d'attente qui écrasait la précédente : une chute suivie d'un début de tour perdait la chute), et une scène arrivée pendant la carte d'ouverture ou le prologue **attend** qu'ils se ferment au lieu de s'écouler dessous. **La DURÉE n'est pas dans le payload** : le retour à la carte se fait au clic sur l'écran du narrateur, ou après un délai réglé dans ses paramètres (défaut 5 s, préférence d'APPAREIL comme le volume, persistée en `localStorage`) |
| `groupe.{identifiant}` | `.groupe.etat` | EtatGroupe + `mouvements?` | table + manettes. **`mouvements`** (diffusion seule, jamais dans `GET /etat`) : `[{type: heros\|monstre, id, depart: {x, y}, chemin: [{x, y}]}]`, les trajets de la résolution qui a produit cet état, que la table rejoue case par case AVANT de poser les positions finales. ⚠ **Dans le même message que l'état** depuis le 2026-09-17 : ils partaient dans un `.mouvement.anime` séparé « juste avant », mais la file `temps-reel` a DEUX workers et l'ordre de publication n'était pas garanti. ⚠ La table **tient toutes les figurines du lot sur leur case de départ dès réception**, puis les fait marcher une à une : tenue une seule à la fois, la suivante sautait à l'arrivée pendant que la première marchait, puis revenait au départ pour refaire le trajet (mesuré, deux gobelins). La caméra ne suit pas le héros actif tant que des monstres marchent |
| `groupe.{identifiant}` | `.mj.reflechit` | {actif} | table + manettes |
| `joueur.{id}` (private) | `.menu.propose` | {menu: {contexte, options: [{id, libelle, type: "action|dialogue|jet|attaque|deplacement", parametres}]}, groupe_id, personnage_id, allie_id} | manette du joueur — `allie_id` non-null (chantier 3a) : c'est le tour de l'allié contrôlé par ce héros, pas le sien |

Un tour de héros = **deux créneaux** (doc 03 §28) : un **déplacement** et une
**action**. Agir AVANT de bouger laisse le déplacement entier, et l'on peut se
déplacer après l'action. Agir APRÈS avoir entamé son déplacement **confisque le
reste** (règle du plateau, 2026-08-07, maintenue par René le 2026-10-09 : elle est
annoncée par `perd_deplacement`, voir §`creneau`). Le menu offre les créneaux encore
libres (le déplacement à la portée **restante**), plus « Terminer le tour »
(`attendre`). Le tour ne passe au héros suivant / aux monstres **que sur décision du
joueur** (`attendre`, ou une action terminante : concentration) — plus de fin
automatique quand les deux créneaux sont pris. **Boire une potion** est une action
gratuite jouable **à tout moment** (onglet Sac, `POST /potions`), même après avoir
déplacé ET agi ; elle ne consomme aucun créneau et ne termine pas le tour.

⚠ `POST /potions` accepte `parametres.sort_ids` — quels sorts récupérer, pour les
potions qui en rendent un **nombre borné** (Potion de magie 3, Potion de rappel
1) ; sans choix, les premiers épuisés. Et il **refuse en 422** une potion
réservée à une autre classe : trois au Barbare, deux à l'Elfe sur les cartes
officielles, la première restriction de classe jamais portée par un consommable
(`Equipement::estAccessible()`). `/moi` la **badge** `utilisable: false` sans la
filtrer — un héros a le droit de PORTER la potion d'un compagnon, la manette
grise seulement le bouton — et `MoteurReactions::soinsDisponibles()` la **filtre**
de l'offre de soin d'urgence, parce que proposer un soin que la résolution
refusera est pire que ne rien proposer.

L'option `deplacement` (id `se_deplacer`) porte dans `parametres` l'allonce du
tour, **lancée une seule fois par tour et mémorisée** (doc 03 §3 : base + 1d6) :
`{base, de (résultat du d6), portee (POINTS de mouvement max ce tour — le terrain coûte —, Vent Véloce inclus)}`. La
manette affiche le dé puis une mini-carte tappable des cases accessibles ; le
choix part en `POST choix {option_id: "se_deplacer", parametres: {x, y}}`, que le
moteur revalide contre `portee` (réservé re-lancé en repli si absent).

#### `se_deplacer.parametres.destinations` — le serveur publie les cases atteignables (René, 2026-10-10)

`parametres.destinations: [{x, y, cout}]` — **toutes les cases où ce héros peut FINIR son
déplacement ce tour**, avec ce que chacune lui coûte en POINTS (`cout`, pas un nombre de pas :
Rivière gelée, sable, toile, jungle). Calculée **une fois par le serveur**, à la génération
du menu, par `App\Partie\DeplacementHeros::destinations()` — le **même code que la
résolution** (`FabriqueGrille::pour()` → `Grille::casesAtteignables()` / `parcoursPondere()`,
le même trajet que l'aperçu, les mêmes refus d'arrêt). Elle remplace le parcours pondéré que
`DeplacementSheet.vue` refaisait en JS (six dérives de miroir en un mois ; verdict Jungle
2026-10-10 : un bloc tombé enjambé à l'écran, « 6 points annoncés, 8 payés »). La manette
**éclaire exactement cette liste** et n'en recalcule rien ; le harnais (`vue.py`) la lit au
lieu d'interroger `apercu` case par case.

- **Couvre** : terrain pondéré (`cout_deplacement`, levé par `ignore_terrain_entravant`),
  mobilier et **bloc tombé** (obstacle permanent, `FabriqueGrille`), mur de glace, passage
  par un **allié** (traversé, jamais but), monstres (barrent, sauf mobilité de combat /
  Voile de Brume : traversés, jamais but), meuble franchi (Bracers, Spiderstep : traversé,
  jamais but), mare et brasier (traversés, jamais but), monstre enfumé (idem), portes closes
  et **embrasure** d'une porte non ouverte, **Traverser la Pierre** (cases de roche CONNUES
  de la carte, à portée), **reliquat** après un déplacement partiel (la liste se recalcule
  sur `portee` = points restants à chaque régénération du menu), **détour autour d'un piège
  CONNU** (le `cout` est celui du trajet que le héros prendra, pas du plus court : même
  `DeplacementHeros::chemin()` que l'aperçu). Le **Tunnel de glace** publie sa case d'ENTRÉE
  (la téléportation se joue à l'arrivée, `rep.teleportation`).
  **Trappe de téléportation** (EXT-CARTE2, 2026-10-23 ; `teleportation: 'contact'`) : c'est un PORTAIL,
  pas un tunnel. La marche ne le traverse jamais : entrer dans une trappe, c'est arriver sur sa JUMELLE,
  à coût nul, et y finir son mouvement. La jumelle figure donc parmi les destinations, son `chemin` s'achève
  sur la case d'ENTRÉE (le `cout` publié est celui de cette entrée), et la trappe elle-même n'est jamais
  une destination. Une jumelle occupée ou non découverte n'est pas une destination. Au passage, le
  payload de déplacement porte `teleportation: {de, vers, passage?}` où `passage = {nom, jet, degats,
  retenus}` (`jet` : la face du dé de combat jeté, `degats` : PV perdus sur un crâne, `retenus` : PV
  réellement retirés) ; la marche s'arrête là (`deplacement_restant = 0`). Un monstre qui entre dans une
  trappe est porté sur la jumelle et son payload `deplacement` porte `teleportation: {de, vers}` : son
  tour s'achève, sans frappe, et il ne jette aucun dé. Un ALLIÉ (mercenaire) ne franchit pas une trappe :
  sa grille lui ferme la case-portail (`Grille::fermerPortails()`) — décision, non sourcée.
- **Elle remplace les drapeaux de mouvement d'`entites[]`** (2026-10-15) : `franchit_figures`,
  `ignore_terrain_entravant`, `franchit_mobilier` et `traverse_roche` (celui de l'aperçu de trajet
  reste) — des décisions qui ne voyageaient que pour que la manette cesse de les re-déduire — ne sont plus publiés, plus aucun écran ne les lisant
  depuis cette liste (le moteur, lui, lit toujours le talent, la pièce ou le buff à la source,
  dans `DeplacementHeros::grille()`). `MobiliteCombatRogueTest` (la case derrière un monstre figure
  pour un Rogue, pas pour un barbare) et `TerrainJungleTest` (le `cout` publié d'un héros aux Ronces
  complices) épinglent la décision DANS la liste ; deux tests scellent l'absence des quatre clés
  (`MobiliteCombatRogueTest`, `TraverserLaPierreAnnonceTest`).
- **C'est la LISTE BLANCHE.** `POST choix {option_id: "se_deplacer", parametres: {x, y}}`
  est relu par le résolveur contre `DeplacementHeros::destinations()` recalculée sur l'état
  présent (pas contre le menu en cache) : toute case hors liste est refusée en 422 (« Destination
  illégale »), sans rien dépenser. `POST deplacement/apercu` **reste** pour le trajet exact et
  les pièges connus de la case touchée ; il ne décide plus quelles cases éclairer. Il refuse
  désormais aussi, comme le résolveur, une case occupée par un allié (`atteignable: false`).
- **Option vide = option absente.** Si la liste est vide (héros encerclé, tout est mur), le
  menu n'offre pas `se_deplacer` — pas de bouton mort. `destinations` vaut `[]` (jamais
  `null`) quand le serveur ne peut pas trancher (pas de carte, pas de position, héros à terre).
- **Ordre** : par ligne puis par colonne, indépendant du parcours.
- **Taille mesurée** (2026-10-10) : une entrée ≈ 25 octets JSON ; 8 points en grande salle
  dégagée = 144 cases = 3 583 octets (menu entier : 4,5 Ko).
- **Cas particulier inchangé** : `s_ecarter_du_bloc` porte déjà sa propre liste blanche
  (`parametres.cases`, au plus deux), et `se_deplacer_allie` ses `destinations` d'approche
  (forme différente : `{cle, nom}`, un ADVERSAIRE à approcher et non une case).

⛔ **AUCUNE FUITE D'INFORMATION CACHÉE** (exigence de René, 2026-10-10). La liste ne dit rien
que le joueur ne sache déjà ; ce qui est caché n'est **ni présent, ni absent, ni plus cher** :
- un **piège caché** est une case ORDINAIRE — publiée si atteignable, au coût normal, sans
  champ ni marqueur, et le trajet ne le contourne pas (la forme de la route le trahirait).
  Seuls les pièges CONNUS (`detecte`, `fosse_ouverte`, `mare_acide`, `desarme`, `declenche`, `retient` —
  ceux de `EtatGroupe.carte.pieges`) infléchissent le chemin ;
- un **passage secret non découvert** est un mur (porte non ouverte, embrasure close — la
  carte la peint en roche) ;
- le **brouillard** est un obstacle : toute case que `EtatGroupe::casesConnues()` rend `b`
  (salle non révélée, couloir derrière une porte close) n'est ni destination, ni passage, ni
  raccourci de coût. Un monstre caché (non révélé) dans une zone inconnue ne retire donc
  aucune case et n'en renchérit aucune ;
- un **faux coffre de Dreadshifter** (monstre caché SOUS un meuble) se refuse comme n'importe
  quel meuble : `DeplacementHeros::refusArret()` teste le meuble AVANT la figure.
`DestinationsDeplacementTest` pin ces quatre cas par des cartes jumelles (avec / sans le
secret : listes **strictement identiques**, et chemin d'`apercu` vers une case au-delà).

#### Unthreatened Movement — sans menace, le dé compte 4 (FL-Q p. 7, First Light, 2026-09-30)

⚠ **« without an active monster on the board, each red die for movement
counts as a 4 instead of being rolled » (2 dés → 8, 1 dé → 4).** Chez nous
(base + UN SEUL d6, écart assumé) : sans **monstre actif révélé** n'importe où
sur le plateau de la quête (`Quete::monstreActifRevele()`, même filtre que
l'ambiance sonore de la table), le dé — et celui des *Bottes elfiques* — n'est
**pas lancé** : sa valeur est directement `4` (`App\Engine\Deplacement::VALEUR_SANS_MENACE`).
`App\Models\Quete::monstreActifRevele()` est le **seul** point de passage de
cette question, lu par `MenuMoteur::deplacementDuTour()` **et** le repli de
`ResolveurTour::resoudreDeplacement()`.

`{..., sans_menace}` rejoint `de_annule`/`de_annule_par` dans `parametres` de
l'option `se_deplacer`, dans `detail_deplacement_tour` (colonne, §2.16), et
dans `deplacement.sans_menace` de la scène de table (§ ci-dessus,
`.table.scene`) — **la DÉCISION, publiée déjà prise**, jamais recalculée côté
client (`docs/regles/front-manette-et-table.md`).

⚠ **Indépendant de `de_annule`, jamais en conflit avec lui** : un dé annulé
(Armure de plates) reste annulé, menacé ou pas — `sans_menace` ne remplace que
le JET, `de_annule` décide seul si la valeur (fixe ou lancée) compte dans le
total. Les deux clés peuvent donc être vraies en même temps sans rien dire
d'incohérent : le dé vaut 4, et ne compte pas.

⚠ **Conséquences mesurées, assumées plutôt que corrigées en douce** :
*Évanescence* ne se rompt jamais sur un dé « sans menace » (4 < le seuil de
rupture, 5) — cohérent, pas un bug ; et l'usure des *Bottes elfiques* sur « dés
identiques » (`MotsClesEquipement::USURE_SUR_DES_IDENTIQUES`) est **désactivée**
quand `sansMenace` est vrai, parce que deux dés fixés à 4 seraient *toujours*
identiques là où la carte parle d'un coup de chance sur un jet réel.

#### Le malus d'armure se VOIT sur le dé (2026-09-24)

⚠ **`de` mentait depuis l'origine.** Le malus de l'armure était absorbé dans le
total, puis `de` était **reconstitué** comme `total − base`. Avec l'Armure de
plates (`malus_deplacement: 2`), un vrai 5 s'affichait « dé 3 » — la face
montrée était le jet MOINS le malus — et un jet de 1 ou 2 faisait tout
simplement disparaître le dé (`de: null`). Le malus n'était nommé qu'en texte
sur la table (« − 2 (armure) »), et nulle part sur la manette. Il ne pouvait pas
en être autrement : seul `deplacement_tour` (le TOTAL) était persisté, si bien
qu'au premier menu régénéré en cours de tour la face réelle était perdue.

Le détail du jet est désormais **persisté** au moment du lancer (colonne,
jamais un cache — la règle consolidée du projet), et publié tel quel :

`{base, des: [int], de_annule, de_annule_par, portee}`

- `des` — les faces **réellement tombées**, jamais reconstituées ;
- `de_annule` — la **DÉCISION** : le dé de mouvement ne compte pas ce tour ;
- `de_annule_par` — le **nom** de la pièce qui l'annule (« Armure de plates »),
  pour que l'écran dise *pourquoi* ;
- `de` reste publié pour les lecteurs existants, **égal à la face réelle**.

#### L'Armure de plates FAIT PERDRE LE DÉ (René, 2026-09-24)

⚠ **La valeur précédente venait de la mauvaise source.** `malus_deplacement: 2`
(« a 2 square movement penalty ») sortait de la conversion FAN Sjeng
(`reference/16_armurerie.md` §2.2, « historique »). La carte **officielle** 2021
— celle que René a photographiée, et dont le §2.1bis dit qu'elle **PRIME** sur
Sjeng — écrit : *Plate Mail*, « +2 dés de défense, mais **1 seul dé rouge de
mouvement** ». La règle dure du projet (« ne jamais semer une valeur que les
livrets ou les cartes ne sourcent pas ») aurait dû l'emporter ; un paragraphe
défendait pourtant −2 au motif que retirer le dé coûtait « −3,5 cases en moyenne
et rendait le déplacement déterministe » — argument juste, mais posé sur un
texte qui n'était pas la règle.

Au plateau, un héros lance DEUX dés et la plate lui en retire UN. Chez nous
(base de classe + UN seul d6, écart assumé de René), « retirer un dé » retire
**le seul dé** : le héros en plate avance de sa **base**, point. C'est coûteux —
3,5 cases en moyenne — et c'est voulu : c'est ce que valent 850 or et +2 dés de
défense. Et c'est ce qui donne tout leur sens au **Chevalier** et à la Forge
**Allégée**.

⚠ **Le dé est quand même LANCÉ, puis barré d'un ✕** — la manette et la table le
montrent tomber, puis le rayent, avec la pièce qui l'annule. Supprimer le lancer
aurait rendu la pénalité invisible, exactement le défaut qu'on corrige : le
joueur doit voir ce qu'il aurait eu.

⚠ **Pas de ✕ quand le dé compte — et c'est la DÉCISION serveur qui le dit,
jamais le client.** Deux exemptions, tranchées au même point de passage dans
`Equipement` : le **Chevalier** (« les armures ne nuisent pas à son
mouvement ») et l'amélioration **Allégée**, sur son propre exemplaire. Le client
lit `de_annule`, il ne regarde ni la classe ni la forge.

⚠ Le changement de la ligne de catalogue existante passe par une **migration**
(jamais un re-seed destructeur), et l'arbitrage de `reference/16_armurerie.md`
est réécrit pour dire quelle source fait foi.

⚠ **L'ÉTAT DE CHOC (René, 2026-10-01) lit EXACTEMENT la même décision**, sans
être une troisième exemption à écrire : « one red movement die » (AtOH p. 9)
se lit comme la Plate Mail, via le même `$deAnnule` de `App\Engine\Deplacement`
— une seule interprétation de cette phrase dans tout le projet. Mais c'est une
UNION, jamais une délégation à `Equipement::detailDeDeplacementAnnule()` : le
Chevalier et Allégée exemptent le MALUS D'ARMURE, pas le choc, qui « applies to
every creature » — un Chevalier en choc perd son dé comme n'importe qui.
`de_annule_par` nomme les deux sources si elles coïncident (`"Armure de
plates + État de choc"`).

#### Aperçu du trajet (2026-09-17)

⚠ **Le trajet a des conséquences mécaniques** : `MoteurPieges::controlerChemin()`
contrôle les pièges **case par case** le long du chemin, et une chausse-trappe ou
des racines l'écourtent. Le joueur ne désignait pourtant qu'une DESTINATION — la
route était choisie par le serveur (Dijkstra, la moins chère) et découverte à
l'animation. René, 2026-09-17 : « que la figure utilise le vrai chemin ».

`POST /api/groupes/{identifiant}/deplacement/apercu {x, y}` rend **ce chemin-là**,
calculé par le MÊME code que la résolution (`ResolveurTour::grilleDeplacement()`,
point de passage unique de « sur quoi ce héros marche-t-il ? ») : la manette le
dessine sur sa mini-carte, avec les pièges CONNUS qu'il traverse, et le joueur
confirme. C'est un appel serveur et non un second BFS client : un chemin
re-dérivé en JS pourrait désigner une autre route de même coût, donc d'autres
pièges — la sixième dérive de miroir de cette famille.

⚠ **L'aperçu ne révèle RIEN** : `pieges` ne liste que les pièges déjà publiés dans
`EtatGroupe.carte.pieges` (détectés / désarmés / déclenchés). Les pièges cachés,
les chausse-trappes et les racines qui tronqueraient la course n'y figurent pas —
les publier ferait de l'aperçu un détecteur de pièges gratuit.

⚠ C'est un **aperçu**, pas une réservation : le résolveur recalcule tout au moment
du choix (une réaction hors tour a pu déplacer une figurine entre les deux).

⚠ **`traverse_roche`** (2026-10-09, décision de René sur le verdict Morcar) : le trajet
traverse-t-il de la ROCHE (Traverser la Pierre, `franchit_mur`) ? `ResolveurTour::apercuDeplacement()`
le décide sur la grille même de la résolution : `true` dès qu'une case du chemin est de la
roche. La manette ne le devine pas : elle lit ce booléen et prévient AVANT le second tap :
« une fois ton déplacement fini, tu ne pourras plus revenir dans la roche — et tu tombes si ton
tour finit dans la roche » (`verifierRocheMortelle()`, appelée à la fin du tour).
Ce que le moteur tient, et que l'annonce dit exactement : l'intangible vit pendant le créneau de
déplacement (sort `ce_tour`, lu par `MoteurSorts::traverseRoche()`). Un héros qui s'arrête dans
le couloir avec des points restants peut encore y rentrer ; une fois le déplacement fini
(reliquat à zéro, ou action jouée qui le confisque), plus aucun pas dans la roche ce tour : le menu
n'offre plus `se_deplacer`, et `POST choix` refuse en 422 (« Option illégale : elle ne figure pas
dans le dernier menu proposé. »). ⚠ Le verdict parlait d'une consommation « à la fin du
déplacement » ; c'est le même effet en pratique, pas un mécanisme distinct.

### Une action, puis un sous-choix (2026-09-01)

Le menu ne porte plus **une option par sort** : il porte **une option qui porte
la liste des sorts**. Mesuré en partie réelle, le menu d'un magicien niveau 1
comptait **14 options dont 9 sorts**, là où le doc de conception fixe « 2 à 5
options claires » (doc 13 §3.1). C'est la leçon du ciblage, un cran plus haut :
*l'option ne doit pas ÊTRE le sort, elle doit PORTER la liste des sorts.*

| option | liste | entrée |
|---|---|---|
| `lancer_sort` (`type: sort`) | `parametres.sorts[]` | `{cle, sort_id, nom, element, sort_type, disponible, description, cibles?, mode?, porte?, case?}` — **`description`** (2026-10-09) : ce que le sort FAIT, tiré du catalogue (`sorts.description`) et décidé par le serveur, sur CHAQUE entrée — la manette l'affiche sans rien recomposer (verdict Morcar § 5 : Voile de Brume n'était décrit nulle part) |
| `lancer_sort_dread` (`type: lancer_sort_dread`, **2026-10-29**, Talisman du Savoir maudit) | `parametres.sorts[]` | `{cle: "sort_dread:{nom}", nom, zone: "rayon"\|"salle", cibles: [{instance_id, nom}]}` — offert AU PORTEUR d'un objet portant `sorts_dread_porteur`, en action ; ne sont listés que les sorts **encore jouables** (une fois par quête, `capacites_utilisees` `sort_dread_porteur:{nom}`) et qui ont une cible légale (`SortsDreadPorteur::entrees()`). **Rayon** (`zone: rayon`, Éclair de Chaos) : `cibles` = les figures alignées sur une des huit directions, jusqu'au mur ou à la porte close ; le choix envoie `parametres.cible_id` (liste blanche revalidée) et le serveur en tire la direction. **Salle** (`zone: salle`, Tempête de feu) : `cibles: []` — rien à désigner, la salle entière, et l'option se joue sans troisième niveau. Jamais offert en couloir (`hors_couloir`) ni à une figure immunisée aux sorts. Le libellé du menu : « Lancer un sort de Dread » (icône `auto_fix_high`). **Résultat** : `{type: "sort_dread_porteur", option_id, sort, zone, personnage, personnage_id, touches: [{type: "monstre", instance_id, nom, degats, vaincu, changement_phase, reaction_monstre, reddition_monstre} \| {…, immunise: true}], mind_gagne, pv_mind}` — +1 PV de Mind au lancer, plafonné au maximum du porteur (`mind_gagne` dit le gain réel, `0` si le porteur est déjà au plafond) ; journalisé en `combat`, fil (`JournalCombat::TYPES`) et scène `genre: "sort"` de la table. |
| `lire_parchemin` (`type: parchemin`) | `parametres.parchemins[]` | idem + `inventaire_id` (et `description`, idem) ; un parchemin de sort à emplacement (mur, Clairvoyance, voile) porte les MÊMES entrées que le sort connu, `mode` et `cases`/`salle` compris (2026-10-08) ; un parchemin **à plusieurs usages** (`effet.charges`, Prophecy of Telor, 2026-10-29) suffixe son `nom` de « (N usages restants) » — décidé par le serveur, le reste de CET exemplaire (`MoteurCharges::restantes()`) ; chaque lecture dépense une charge, réussie ou non, et le résultat porte `charges_depensees` comme tout objet à charges ; un héros qui ne lance pas de sorts lit sur un **jet de Mind** (`jet: {attribut, difficulte, des_lances, succes, issue, faces}`) — raté, `gaspille: true`, aucun sort : le fil dit « tente de lire … — jet de Mind raté : le parchemin est perdu » avec les dés, la table ouvre une scène « Jet raté — le parchemin est perdu » ; réussi, le fil ajoute « déchiffre le parchemin (jet de Mind réussi) » avec les dés avant les lignes du sort (2026-11-06 — avant, l'échec s'affichait comme un sort lancé) |
| `utiliser_objet` (`type: objet_libre`) | `parametres.objets[]` | `{cle, inventaire_id, nom, detail, cout: gratuit\|action, quantite, cibles?}` |
| `se_concentrer` · `sacrifier_pour_sort` | `parametres.sorts[]` | `{cle, sort_id, nom, …}` |

Le client répond **à plat** : `POST choix {option_id, parametres: {cle, cible_id?, cible_type?}}`.

- ⚠ **La liste EST la liste blanche.** `entreeChoisie()` vérifie l'appartenance
  de `cle` et répond 422 sinon. Sans cela, un client lancerait un sort de son
  répertoire **avec les cibles d'un autre** — hors ligne de vue et hors du
  typage de cible que `ciblesLegales()` avait calculé pour ce sort-là.
- ⚠ **`cibles` reste PAR ENTRÉE.** Un sort de dégâts ou mental à **cible unique**
  (`cible: monstre`) ne liste que des monstres depuis le 2026-10-09 (décision de
  René : la liste suit la carte) ; un soin liste les héros, lanceur compris ; un
  sort sur soi personne ; un sort de **zone** n'a pas de liste du tout. Une liste
  unique au niveau de l'option serait fausse pour cinq des neuf sorts d'un magicien.
- ⚠ **La profondeur suit la donnée** : le troisième niveau (ciblage) ne s'ouvre
  que si l'entrée porte des `cibles`. *Traverser la Pierre* et une potion de
  soin partent du deuxième.
- ⚠ **`mode: pose_mur_magique`** (*Wall of Stone*, 2026-10-06, **deux cases**
  depuis le 2026-10-05) : une entrée PAR PAIRE de cases libres contiguës, la
  première adjacente au lanceur, `cases: [{x, y}, {x, y}]` — jamais une
  base-entry sans case, comme `mode: ouvre_porte`/`porte` juste au-dessus pour
  le Génie. `POST choix {option_id, parametres: {cle}}` suffit : la paire est
  déjà fixée par l'entrée choisie, le client n'a rien de plus à fournir. Le
  payload rendu porte `cases` (les deux cases) et `mobilier` (une seule entrée,
  `l`×`h` = 2×1 ou 1×2 selon la paire, `pv_body: 1`, `defense_dice: 6`). Le parchemin
  `Parchemin : Mur de Pierre` (`lire_parchemin`, 2026-10-08) offre les MÊMES paires,
  `cle: parchemin:{inventaire_id}:mur:…`, et passe par le même point de passage
  (`ResolveurTour::poserMurMagiqueSort()`) : une règle, deux entrées de menu.
- ⚠ **`zone: carre_2x2`** (*Spell Scroll — Ice Storm* → parchemin **Tempête de Glace**, 2026-11-13, lot 3 de
  `docs/plan-parchemins-glace.md`) : sur le modèle du Mur de Pierre, une entrée PAR CARRÉ possible —
  `cle: parchemin:{inventaire_id}:carre:{x},{y}` (coin haut-gauche), `cases: [4 × {x, y}]`, `touches: [{type, id, nom}]`
  (monstres ET héros du carré, lanceur compris : « each monster and hero in that area »), et un `nom` qui le dit déjà
  (« Tempête de Glace — carré en 7,4 : Gobelin, Orque, Grombar » : le nom du sort d'abord, plusieurs parchemins de
  zone pouvant être au sac). Le sort CONNU suit la même forme, `cle: sort:{id}:carre:{x},{y}`. Les 4 cases sont des
  cases JOUABLES (ni roche, ni porte close) : le seul juge est `MoteurSorts::zoneLegale()` (salle, murs, vue), menu et
  résolution. Un carré n'est publié que si (décisions de René, 2026-11-13) : ses 4
  cases sont dans la SALLE du lanceur (« Cannot be used in corridors » — un lanceur en couloir n'a aucun carré) ; le
  lanceur VOIT AU MOINS UNE des 4 cases ; il contient au moins un MONSTRE (le menu ne propose pas un carré qui ne
  frapperait que des héros). `POST choix {option_id: "lire_parchemin", parametres: {cle}}` : le carré est fixé par
  l'entrée, revalidé (`entreeChoisie`). Chaque figure du carré est attaquée SÉPARÉMENT à 3 dés de combat, sans
  défense ; tir ami sur les héros ; le Brassard de Glace réduit de 1 (« reduces the damage from an Ice Storm spell »).
  Résultat : la forme des sorts de ZONE (`zone: "carre_2x2"`, `cases`, `resultats[]` — `cases` est publié pour TOUTE
  zone, contact compris). La réduction du Brassard s'applique au tir ami du parchemin comme au sort du Dread
  (`MoteurDegats::infligerAHeros()`, sources `sort_dread` ET `tir_ami`). Pas de `type_degat: froid`, comme la Tempête
  du Dread : l'immunité au froid l'annulerait entière au lieu de la réduire. La manette liste les carrés
  (feuille de choix) ; la table et la mini-carte peuvent éclairer `cases`.
- ⚠ **`mode: pose_pont`** (*Spell Scroll — Ice Bridge* → parchemin **Pont de Glace**, 2026-11-13, lot 4 de
  `docs/plan-parchemins-glace.md`, décisions de René du lot 0) : une entrée PAR ÉLÉMENT pontable —
  `cle: parchemin:{inventaire_id}:pont:{nature}:{x},{y}` (`nature` = `piege`|`terrain`, un piège et une plaque pouvant partager
  une case ; la première case de l'élément, ordre `y` puis `x`), `mode: "pose_pont"`,
  `cases: [{x, y}, …]` (TOUTES les cases de l'élément : « autant de tuiles Magic Ice qu'il en faut », une tuile = une
  case, livret F5815 p. 4), `element_pont: {nature: "piege"|"terrain", nom}` (`element` est déjà l'école du sort, comme
  sur toute entrée), et un `nom` qui dit tout (« Pont de Glace — Fosse
  en 7,4 », « Pont de Glace — Rivière gelée en 5,2 (3 cases) »). Le sort CONNU suivrait la même forme (`sort:{id}:pont:…`).
  Le seul juge est `MoteurSorts::elementsPontables()`, menu ET résolution. Un ÉLÉMENT est :
  - un **piège** du plateau dont la ligne de catalogue porte `effet.pontable` (Fosse, Fosse des ténèbres, Fosse longue,
    Piège à lances, Chute de blocs, Lame balançoire, Mare d'acide, Piège de lianes), dans un état ARMÉ ET CONNU
    (`MoteurPieges::ETATS_CONNUS_ARMES` : `detecte`, `fosse_ouverte`, `mare_acide`) — un piège caché ne se cible pas,
    personne ne le sait là ; une Chute de blocs TOMBÉE (`bloc`) n'est plus un trou. Une Fosse longue est UN élément de
    deux cases (ses entrées partagent `groupe_id`) ;
  - une **plaque de terrain** dont la ligne de catalogue porte `effet.pontable` (Glace glissante, Glissière de glace,
    Rivière gelée, Sables mouvants, Sol meuble, Mare, Trappe de téléportation) : toutes les cases de même `groupe_id`,
    ou la case seule si elle n'a pas de groupe.
  Il n'est offert que si : le lanceur VOIT AU MOINS UNE de ses cases (la ligne de vue des sorts visés,
  `filtrerLigneDeVue()`) ; AUCUNE figure (héros, monstre, allié) ne se tient sur l'une de ses cases ; il n'est pas déjà
  sous un pont. Aucun élément → le parchemin n'est pas offert (le menu ne propose pas un sort sans effet).
  `POST choix {option_id: "lire_parchemin", parametres: {cle}}` : l'élément est fixé par l'entrée, revalidé (`entreeChoisie`).
  **Effet** (point de passage unique `MoteurTerrain::poserPont()`), PERMANENT jusqu'à la fin de la quête (il vit dans
  `cartes.grille`, donc dans la reprise) : chaque case de l'élément reçoit une entrée de terrain **Glace magique**
  (`terrains.effet.pont`), qui REMPLACE l'entrée de terrain qui s'y trouvait (son `terrain_id` gardé en `sous_pont` sur
  l'entrée, jamais relue par les règles) et prend `groupe_id: "pont-N"` ; chaque piège ARMÉ d'une de ces cases passe à
  l'état **`sous_pont`** (`MoteurPieges::ETAT_SOUS_PONT`, hors `ETATS_ARMES` et `ETATS_CONNUS_ARMES`). Aucune règle
  neuve dans les lecteurs : la Glace magique coûte 1, ne bloque rien, n'a ni jet ni dégât, et un piège `sous_pont` ne se
  déclenche plus, ne se saute plus, ne se contourne plus, ne se désamorce plus. Conséquences : plus de chute, plus de
  glissade, plus d'enlisement, plus de téléportation sur ces cases ; **les monstres l'empruntent** (la Glissière leur
  était interdite, le pont non). Résultat : `{mode: "pose_pont", pont: true, cases, element: {nature, nom}}` (`nature` et non `type` : `type` est réservé aux types d'action du registre des annonces), journalisé,
  une phrase au fil (« Aldric lit Pont de Glace : un pont de glace enjambe la Fosse »). `carte.pieges[]` ne publie pas un
  piège `sous_pont` (le pont le couvre) ; `carte.terrain[]` publie la Glace magique comme tout terrain, avec
  `pont: true` (décision publiée, voir `carte.terrain[]`).
- ⚠ **`mode: vision_salle`** (*Clairvoyance*, 2026-10-08) : une entrée PAR SALLE
  NON DÉCOUVERTE, `salle: <index>`, nom avec le repère de la salle (« au est, à 2
  cases ») et **jamais** son contenu. Le résultat (`vide`, `monstres` par nom,
  `pieges` en nombre, `texte`) ne montre QUE cette salle ; il part au journal et
  à la scène de table « Vision à distance ». Ne modifie ni le brouillard ni
  `salles_decouvertes`. ⚠ **Rendu (2026-10-08)** : le fil porte `« {Acteur} lance
  Clairvoyance — {texte} »` (sans `texte`, la ligne ne disait que « lance »), et la
  MANETTE de celui qui lance affiche `resultat.texte` (nom : `resultat.sort.nom`)
  jusqu'à fermeture ou au choix suivant — le serveur décide le texte, le client le lit.
  Le parchemin de Clairvoyance (`lire_parchemin`, 2026-10-08) offre les mêmes salles,
  `cle: parchemin:{inventaire_id}:salle:{index}`, avec `inventaire_id`.
- ⚠ **`mode: pose_ombre`** (*Cloak of Shadows* → « Voile d'ombre », 2026-10-08) :
  une entrée PAR emplacement légal (`MoteurOmbre::emplacementsLegaux()` : les
  plus proches du lanceur d'abord, **24 au plus**), `cases: [{x, y}×6]` (un
  rectangle 3×2 ou 2×3), nom « Voile d'ombre — 3×2, au nord-est, à 4 cases ».
  `POST choix {option_id, parametres: {cle}}` suffit. ⚠ **Pas de `cibles`, pas
  d'entrée sans emplacement** ; le sort se lit aussi en parchemin (entrées
  `parchemin:{inventaire_id}:ombre:…`). Le résultat porte `ombre: {x, y, l, h,
  jetons}` et `texte` (décidé par le serveur) ; il part au journal et à la scène
  de table « Zone d'ombre ».
- ⚠ ***Vision du futur* n'a AUCUNE entrée** dans `lancer_sort` ni dans
  `lire_parchemin` : « cast at any time and does not take an action ». Elle se joue
  après un jet, par `/reaction` (§Réactions hors tour), pour le héros qui la CONNAÎT
  **ou** qui porte son parchemin au sac (2026-10-08) : le menu ne l'offre jamais, la
  relance, si.
- ⚠ **`cible: lanceur_dread`** (*Unlearn*, 2026-10-08) : `parametres.cibles` ne
  liste que des monstres **lanceurs de Dread en ligne de vue** qui gardent au
  moins un sort. Le résultat (`mode: oubli_sort`, `sort_oublie`, `texte`) part au
  journal ; le sort oublié reste **pour la quête** (`sorts_oublies_de_quete`) et
  apparaît **grisé** (`disponible: false`) dans la liste d'un héros concerné.
  ⚠ **Rendu (2026-10-08)** : même traitement que Clairvoyance — `texte` dans le fil
  et affiché à celui qui lance (`resultat.texte`). Le sort s'appelle
  **Désapprentissage** au catalogue (`sorts.nom`, migration `2026_10_08_110000`) ;
  « Unlearn » n'est plus que le nom anglais, conservé dans `config/cartes.php`.
- ⚠ **Un sort épuisé reste dans la liste**, `disponible: false`, pour être
  **grisé** — le faire disparaître laissait croire au joueur qu'il l'avait
  perdu. Le résolveur le refuse.
- ⚠ **Un sort à cible sans cible légale n'a AUCUNE entrée** (2026-10-08) — ni
  grisée, ni `cibles: []`. Une liste vide n'est pas une liste : la manette
  l'ouvrirait comme un niveau sans choix, avant que le résolveur ne refuse
  « Cible requise ». Donc `cibles`, quand il est présent, est **toujours non
  vide**. Cas réels : *Désapprentissage* sans Sorcier de Dread en vue ; *Boule de
  Feu* sans monstre en vue (cible unique, 2026-10-09 — jamais le magicien à sa
  place) ; *Conte inspirant* d'un Barde seul, qui ne se vise jamais lui-même (« excluding
  yourself »). C'est la règle des sorts à emplacement (*Mur de Pierre*,
  *Voile d'ombre*, *Clairvoyance*) : pas d'emplacement légal, pas d'entrée. Un
  sort **épuisé** reste lui grisé — il est au héros, il revient ; un sort sans
  cible **attend** une cible. Si `lancer_sort` n'a plus aucune entrée, l'option
  ne paraît pas. Même règle pour `lire_parchemin` (même liste de cibles, même
  résolveur).
- ⚠ **Le coût d'un objet dépend de l'OBJET**, pas du type d'option : la liste
  mêle le gratuit (potion, chausse-trappes, fumigène) et le payant (eau bénite,
  « instead of attacking »). L'option est `objet_libre` et `resoudreUsageObjet()`
  dépense l'action lui-même. La liste ne contient que du gratuit quand le héros
  a déjà agi.
- ⚠ **Cible d'un objet** (2026-10-17) : une entrée de `utiliser_objet` qui porte
  `cibles` exige un `cible_id` (`parametres.cle` + `parametres.cible_id`). Sans
  `cible_id`, 422 « Cible requise : parametres.cible_id … » ; avec un `cible_id`
  hors de la liste, 422 « Cible illégale pour cet objet. ». Le message dit
  donc ce qui manque, et « illégale » ne sert que quand la cible est fournie.
- ⚠ **La navigation est une PILE** côté manette, et chaque retour **nomme sa
  destination** (« Retour aux sorts », « Retour aux actions »). Un retour qui
  ramènerait au menu d'action depuis le ciblage ferait recommencer le choix du
  sort. Un tap sur le fond dépile d'un cran ; un nouveau menu vide la pile.

⚠ **`POST /potions` est RETIRÉE.** Boire passe par `utiliser_objet`, comme tout
le reste — une voie, une validation, un journal. Conséquence assumée : on ne
boit plus hors de son tour, ni au hub — **sauf** les potions de
`MotsClesEquipement::CLES_AU_HUB` (Potion of Charm, « Drink this potion between
quests »), bues par `POST /groupes/{identifiant}/potions/boire-au-hub` (lot 1b,
2026-10-08) : au hub il n'y a pas de menu, donc une route dédiée, et elle
REFUSE toute autre potion. Le cas d'urgence reste couvert par
`MoteurReactions`, qui propose les potions du sac quand un héros tombe.

**Les dés de RÉSISTANCE se dessinent (2026-09-24).** ⚠ Ils étaient calculés,
publiés, et **dessinés nulle part** (René : « pour les sorts d'attaque avec un
lancer de dés pour résister, on ne voit pas le lancer de dé »). Deux payloads
muets :
- sort de héros à `resistance: des_rouges` (*Boule de Feu*, *Trait de Feu*) : la
  cible lance des dés rouges, publiés en `des_resistance` — que seul le
  compendium mentionnait, en texte ;
- sort du MJ contre un héros : le jet de Mind du héros, publié en `faces` (+
  `mind_cible`, `issue`) — que le fil ne lisait QUE pour briser une condition
  après coup, en texte brut (« · crane, bouclier_blanc »).
Le fil du combat et la scène de table les dessinent désormais **comme les dés
d'une attaque** (même composant de dés, même ton), avec le nom de celui qui
résiste. ⚠ **Aucun payload ne change** : les faces y étaient déjà. C'est un
défaut de RENDU — « un payload muet est le même défaut qu'aucun payload ».

### Un talent qui s'active tout seul se VOIT (2026-09-25)

René : « on devrait afficher un popup quand un pouvoir s'active de manière
passive ». Un effet automatique que rien n'annonce est injouable (règle dure) ;
jusqu'ici la plupart des talents passifs jouaient **en silence** — une porte
secrète apparaissait, un poison glissait, un dé raté était relancé, sans que le
joueur sache que c'était SON talent.

**Qui est concerné — liste fermée**, décidée avec René. Les mécaniques sont
celles de `App\Engine\MotsClesTalent`, et le registre des talents annoncés est
testé **dans les deux sens** (toute mécanique de la liste a un point
d'annonce ; aucune annonce ne part d'une mécanique hors liste) :

- *événement* : `detection_pieges_adjacents` (Œil du mineur),
  `detection_portes_secretes` (Parler à la pierre, Lecture des lieux),
  `alerte_pieges_adjacents` (Sens du piège), `bonus_des_defense` à condition
  `premiere_attaque_du_combat` (Garde tenace, Refrain vaillant, Écorce, Esquive,
  Garde haute), `resistance_condition` (Sang robuste, Sève tenace, Cicatrices),
  `garde_sort_qui_tue` (Chant runique, Appel de la forêt), `resistance_degats_type`
  (Chair impie), `inflige_condition_sur_touche` (Lame vénéneuse),
  `bonus_des_attaque_flanc` (Frappe opportuniste), `ignore_terrain_entravant`
  (Ronces complices), `bonus_or_tresor` (Chasseur de trésor),
  `rarete_butin_amelioree` (Œil du prix), `soin_apres_kill` (Sang chaud : une
  mise à mort réelle rend des PV, dite au point de passage `infligerAMonstre()`),
  `degat_differe_sur_sort` (Flétrissure : un sort qui blesse sans abattre ajoute
  une braise, dite au même point),
  `refaire_fouille_negative` (Flair du
  pisteur : « la fouille est refaite », une seule reprise) ;
- *actifs qui partent seuls* : `relance_des_attaque_rates` (Coup puissant, Bras
  d'acier, Coup sauvage), `attaque_supplementaire_apres_kill` (Sang qui bout,
  Coup de grâce, Soif de sang), `annuler_effet_magique` (Contresort, Verbe
  ancien), `repiocher_carte_piege` (Sixième sens).

Les réactions **proposées** (Inébranlable, Parade au bouclier, Défi du
chevalier, Représailles) n'en font pas partie : elles ont déjà leur offre sur
`joueur.{id}`.

**Payload moteur.** Toute action (héros, monstre, piège, fouille, déplacement…)
dont la résolution a fait jouer un de ces talents porte
`talents_declenches: [{personnage_id, heros, talent, mecanique, icone, effet}]` —
`heros` le nom du porteur, `talent` le nom du nœud (`Competence.nom`), `icone`
celle de `MotsClesTalent`, `effet` la phrase DÉCIDÉE par le serveur (« révèle
une porte secrète », « relance 2 dés ratés », « résiste à Empoisonné »,
« +25 pièces d'or »). Un seul collecteur côté serveur, point de passage
unique : aucun site d'effet ne formate sa propre annonce.
⚠ **`faveurs_declenchees: [{type: 'faveur_peacekeeper', …}]`** (2026-10-08) —
même principe pour les faveurs de Hopekins Rest qui se déclenchent pendant
l'action (Peacekeeper) : `App\Partie\TamponFaveurs`, rendu par `JournalCombat`
dans les lignes du fil en direct. Absent quand il n'y en a pas.

**Fil (`.combat.journal`).** Chaque entrée devient une ligne
`{texte: "<talent> — <heros> : <effet>", ton: "talent", talent: {personnage_id,
heros, nom, icone, effet}}`. `ton` gagne la valeur `talent`. C'est cette ligne
qui porte le popup : elle part par le canal déjà diffusé à tous, y compris
pendant la phase des monstres résolue dans la requête d'un autre joueur.

**Popup.** À la réception d'une ligne `ton: "talent"` :
- l'**écran de table** l'affiche pour tout héros (icône, nom du talent, héros,
  effet), ~3,5 s, fermable ; plusieurs à la suite s'enchaînent en file ;
- la **manette** ne l'affiche que pour SON héros (`personnage_id`), même forme.
Aucune règle n'est redéduite côté client : le texte vient tel quel du serveur.

**Modificateurs de jet (groupe 3) — `des.modificateurs`.** Les talents qui
modifient un jet SANS événement propre (Frénésie et ses pairs sous la moitié des
PV, Élan, Charge du destrier, Tir précis, Flèche perçante, défense contre les
tirs, Bannière, Léger sur ses pieds, malus des monstres au contact, dégâts de
sort, réduction de dégâts subis, +1 dé de Mind ciblé) ne déclenchent **pas** de
popup — un popup à chaque coup serait du bruit. Le jet qu'ils ont modifié porte
`modificateurs: [{source, valeur, sur}]` (`source` le nom du talent, `valeur`
signé, `sur` ∈ `attaque|defense|degats|mind|body`), publié dans le résultat moteur
et recopié par `JournalCombat` dans `des` (fil et `.table.scene`) ;
`JetDes.vue` l'affiche sous la volée (« +1 Tir précis », « −1 Regard qui
glace »).

**La Potion de force sur un jet de Body — `sur: body` (2026-11-06).** René, en partie : « une potion de force devrait aussi donner un bonus de 2 dés au test de force », au premier des deux. La potion porte `bonus_des_body: 2` à côté de `bonus_des_attaque` ; les cinq jets de Body d'un héros (épreuve ou action de Body, désamorçage, saut, levier, poussée) passent par `ResolveurTour::desDeBody()`, qui ajoute les dés, dépense le buff entier (annoncé comme toute fin de buff : « Renforcé (Potion de force) prend fin : dépensé sur un jet de Body ») et publie le modificateur sous le jet (`{source: "Potion de force", valeur: 2, sur: "body"}`). Une attaque qui vient d'abord dépense la potion comme avant.

**Réduction d'un coup de Dread — le Brassard de Glace (2026-11-12).** Un coup de *Tempête de Glace* reçu par le porteur du Brassard porte `modificateurs: [{source: "Brassard de Glace", valeur: -1, sur: "degats"}]` dans son `sort_dread.resultats[]` (`MoteurDegats::dernierModificateurs()`, lu après `infligerAHeros()` par `MoteurDread::frapperHerosDeSort()`), et `JournalCombat::sortDread()` écrit une ligne « <héros> : Brassard de Glace réduit le coup de 1 » dans le fil, en ton `pare`. Une immunité n'a pas de modificateur : un coup annulé est `absorbe: true`, comme avant. Le Brassard n'immunise PAS contre la Tempête de Glace (sa nature n'est plus `froid`) ; il immunise contre Morsure de Froid et les terrains de glace, et contre *Gel de l'Esprit* par `immunite_sorts_nommes` (la cible ne retient pas le porteur, rien n'est publié de plus).

**Un dé à PALIERS — `des.somme_atk` (2026-11-06).** *Canaliser l'Effroi* (résistance `paliers_d6`) ne se joue ni aux dés rouges ni au jet de Mind : UN d6, plus 1 par lanceur adjacent, dont le TOTAL choisit les dégâts par paliers. Chaque victime de `sort_dread.resultats[]` porte `de`, `lanceurs_adjacents` et `total`, et `JournalCombat::desJetUnilateral()` les met en forme : `atk: [de]` (un dé numérique), `touchante: []` (aucune face ne « réussit », le total décide), le bonus en `modificateurs` (`sur: attaque`), et `somme_atk` — la phrase de fin de ligne DÉCIDÉE par le serveur (« total 6 → 2 PV ») que `JetDes.vue` affiche à la place du compte de succès quand elle est présente. Avant ce champ, la table n'ouvrait aucune fenêtre pour ce sort et le fil ne montrait pas le dé (partie réelle, 2026-11-06).

**Sort épargné — `sort_preserve` (2026-09-25).** Le résultat d'un `lancer_sort`
porte `sort_preserve` quand le sort lancé **reste disponible** : `"anneau_de_sort"`
(le sort déclaré au premier tour, son premier lancer — §« L'Anneau de Sort ») ou `"talent"` — *Chant runique* / *Appel de la
forêt*, mécanique `garde_sort_qui_tue` : **le sort qui abat un monstre n'est pas
épuisé** (René ; remplace l'ancien regain au bouclier noir). `sort_preserve_par`
nomme alors le talent. Le fil l'annonce (« Boule de Feu reste disponible (Chant
runique) ») : un sort resté allumé sans explication est un effet automatique muet.

**Ciblage en deux temps.** Une option qui vise (`attaque`, `sort`, parchemin)
n'en désigne **pas** la cible : elle joint les cibles légales dans
`parametres.cibles` — `[{id, type: "monstre"|"heros", nom, nom_base?,
distance?, mains_nues?, des_attaque?, indication?}]` — et la manette ouvre sa feuille de ciblage. Le choix part en
`POST choix {option_id, parametres: {cible_id, cible_type?}}`, **à plat**.
⚠ **Le dual-wielding a changé de forme le 2026-09-18** — voir §« Équiper,
ranger et attaquer passent au sous-choix » plus bas, qui fait foi. Il émettait
jusque-là **une option par arme en main** (`attaquer` / `attaquer_secondaire`,
et leurs jumelles `lancer`), chacune portant `parametres.arme` et ses propres
cibles. C'est désormais **une** option `attaquer` portant `parametres.armes[]`,
chaque entrée gardant **ses propres** `cibles` — car la portée, les diagonales
et le jet appartiennent à l'arme, pas au héros, et c'est cela qui n'a pas
bougé.

⚠ **La profondeur suit la donnée**, ici comme ailleurs : avec **une seule** arme
en main (ou les mains nues), il n'y a rien à choisir et l'option reste **à
plat** — `parametres.arme` + `parametres.cibles`, sans `cle`. La liste
n'apparaît que lorsqu'un choix existe vraiment.

**Capacités de carte** (classes d'extension, 2026-08-12). Elles ajoutent des
options de type `attaque` — donc avec feuille de ciblage et liste blanche — que
le MENU seul peut émettre, leur coût vivant dans `parametres` :

| Option | Type | `parametres` | Carte |
|---|---|---|---|
| `furie_1` / `furie_2` | `attaque` | `{furie: n, cibles}` | *Furie* (Berserker) : n PV de Body contre n dés. Une option par montant — « up to 2 » est un choix, et le plafond est `pv_body - 1` |
| `style_poing` | `attaque` | `{style, cibles}` | *Force de la Montagne* (Moine) : +2 dés, **à mains nues** |
| `frappe_balayee` | `attaque_balayee` | — | *Frénésie sanguinaire* / *Œil du Cyclone* : **aucune cible à choisir**, elle prend tout ce qui touche le héros |
| `toucher_brasier` | `degat_differe` | `{cibles}` | *Toucher du Brasier* : 1 PV maintenant, 2 à la fin du tour suivant de la cible |
| `rayon_{direction}` | `rayon` | `{direction}` | *Esprit Ardent* : un rayon droit ou diagonal, une option par direction où il y a quelqu'un |
| `hurler` | `saute_tour_monstre` | `{portee: 'contact'}` | *Hurlement* (Barbare) : les monstres **à ton contact** perdent leur prochain tour. Aucune cible à choisir ; offerte seulement si un monstre au contact peut recevoir la condition |
| `mot_de_pouvoir` | `saute_tour_monstre` | `{portee: 'vue', cibles: [{id, type, nom}]}` | *Mot de pouvoir* (Barde) : **un** monstre que tu vois (ligne de vue des sorts) perd son prochain tour. `cibles` est la liste blanche que `parametres.cible_id` doit honorer |
| `fleche_{direction}` | `tir_traversant` | `{direction}` | *Flèche traversante* (Elfe) : un tir de l'arme à distance **en main** dans une direction, qui frappe chaque ennemi de la ligne, chacun se défendant aux dés de l'arme. Une option par direction qui porte une cible légale ; un ennemi au contact n'est pas visé (l'arme refuse le contact) |
| `style_vague` | `style` | `{style}` | *Vague Montante* : **interaction gratuite**, aucun créneau |
| `fouiller_pierre` | `jet` | `{style}` | *Parler à la Pierre* : la fouille de zone sans risque d'échec |
| `franchir_dragon_{x}_{y}` | `franchissement` | `{piege, cout, style}` | *Dragon Bondissant* : le saut de fosse réussit d'office |

⚠ Le type `style` est une **interaction** au sens des créneaux (comme
`ouvrir_porte`). Et les libellés de ces options ne sont **jamais** habillés par
l'IA — ils portent le prix (« sacrifier 2 PV », « à mains nues »), qu'une
paraphrase effacerait.

### Équiper, ranger et attaquer passent au sous-choix (2026-09-18)

Trois options portaient encore **une pièce chacune**, dernières survivantes
d'avant la règle « une action, puis un sous-choix » (René, 2026-09-01) : elles
datent de juillet et n'avaient jamais été converties.

| Avant | Après |
|---|---|
| `equiper_{id}` · `equiper_{id}_gauche`, une par pièce et par main | **une** option `equiper` portant `parametres.pieces[]` |
| `desequiper_{id}`, une par pièce portée | **une** option `ranger` portant `parametres.pieces[]` |
| `attaquer` **et** `attaquer_secondaire` quand deux armes sont en main | **une** option `attaquer` portant `parametres.armes[]` |

⚠ **La mesure qui a fondé la règle se reproduisait à l'identique.** Le menu d'un
magicien de niveau 1 portait 14 options dont 9 sorts, là où le doc 13 §3.1 borne
à « 2 à 5 options claires » ; la réponse fut que *l'option ne doit pas ÊTRE le
sort, elle doit PORTER la liste des sorts*. L'équipement faisait pire : une arme
à une main produit **deux** entrées (droite, gauche), si bien qu'un sac de deux
armes, un casque et une armure, plus trois pièces portées, donnait **neuf**
boutons d'équipement. Relevé en jeu le 2026-09-18 : dix options au menu de Grom
avec **une seule** pièce au sac.

**`pieces[]`** — par entrée : `cle` (`"piece:{inventaire_id}"`), `inventaire_id`,
`nom`, et pour `equiper` les `slots` légaux (une entrée qui en porte **deux**
ouvre le troisième niveau — le choix de main — exactement comme une entrée qui
porte des `cibles`) et `remplace` (le nom de l'occupant, quand il y en a un).
⚠ `Equipement::echangeUtile()` reste le point de passage qui écarte l'échange de
deux pièces IDENTIQUES : proposer un geste qui coûte l'action et ne change rien
est une option morte. Il filtre désormais les **entrées**, plus les options.

**`armes[]`** — par entrée : `cle` (`"arme:{slot}"`), `slot`, `nom`,
`des_attaque`, et **ses propres `cibles`**.
⚠ **`cibles` PAR ENTRÉE, et pour une raison mécanique, pas par mimétisme** : la
portée dépend de l'arme. Une arme longue frappe en **diagonale**
(`attaque_diagonale`, voisinage de Tchebychev) là où une arme courte se limite
aux quatre cases orthogonales — `MenuMoteur` le lit déjà pour composer les deux
listes séparément. Une liste commune au niveau de l'option offrirait, avec la
dague, une cible que seule la hallebarde atteint.

⚠ **`lancer` reste une option À PART**, et ce n'est pas une inconséquence :
jeter son arme n'est pas frapper avec: la pièce est **détruite**, et son libellé
porte ce fait mécanique qu'une paraphrase effacerait. Elle porte néanmoins la
même liste quand plusieurs armes sont jetables.

⚠ **Une arme qui refuse le contact frappe À MAINS NUES** (décision de René, 2026-10-15) :
une arme `inutilisable_adjacent` (Arbalète, arcs, Fronde, Dague de jet magique) ne tire jamais sur un
monstre au contact — mais le héros n'est pas désarmé pour autant. Chaque monstre AU CONTACT figure
alors sous `attaquer` (jamais sous `lancer`), son entrée de cible portant la décision, déjà prise par
le serveur : `mains_nues: true`, `des_attaque` (les dés réels de ce coup, ceux des mains nues — le
`des_attaque` de l'entrée d'arme est celui du tir, il ne vaut pas ici) et `indication` (la phrase à
afficher, « à mains nues (2 dés) »). Les cibles à distance gardent l'arme : même liste, mêmes
entrées, `distance: true`, sans ces trois clés. La manette affiche `indication` telle quelle, sans
rien re-déduire. Le résolveur applique la MÊME règle (`Objet::interditAuContact()`, au point de
passage de la frappe `ResolveurTour::frapper()`) : un coup au contact d'une telle arme se résout
à mains nues, l'arme reste en main (rien n'est perdu) ; la liste portée par l'option reste la liste
blanche. Seul un `lancer` au contact d'une arme qui l'interdit reste refusé (422). Une arme jetable
visée hors contact ne figure toujours que sous `lancer` (libellé « Lancer X (perdue) »).

### `creneau` — chaque option dit ce qu'elle coûte

Depuis 2026-09-18, **toute option de menu porte son `creneau`** :
`"mouvement"`, `"action"`, `"interaction"` (gratuit) ou `"tour"` (terminant).
C'est la valeur de `ResolveurTour::creneauOption()`, publiée telle quelle.

La manette affiche **∞** à la suite des options `interaction` — un geste qui ne
dépense rien doit se voir, sans quoi le joueur l'économise comme s'il coûtait.
Ouvrir une porte, se délester, activer un style, proposer la retraite : tout
cela est répétable et n'entame aucun créneau.

⚠ **Le client LIT ce champ, il ne le re-dérive pas.** C'était jusqu'ici une
règle serveur recopiée en JS dans `ActionTab.creneauConsomme()`, et ce miroir a
menti **trois fois** : `actionner_levier` s'y croyait gratuit après que le
serveur lui eut donné un prix (2026-08-24), `objet_libre` y manquait tout à
fait, et l'attaque y ignorait le bonus d'héroïsme. Une quatrième a été évitée
de justesse en rendant `jeter` gratuit. Publier la décision supprime la cause :
`creneauConsomme()` bascule sur `option.creneau` au lieu du `switch` sur
`option.type`.

⚠ Ce que le champ NE remplace PAS : les deux exceptions qui dépendent de l'ÉTAT
du héros et non du type d'option — `attaque_supplementaire` (Potion d'héroïsme,
Rage guerrière) et `sort_bonus_disponible` (Réserve arcanique, Baguette de
Rappel). Elles restent publiées à part dans `entites[]`, parce qu'une même
option d'attaque est tantôt permise tantôt refusée selon qui la regarde. Le
`creneau` dit le prix ; ces drapeaux disent qui a déjà payé.

**`relever` est une ACTION, plus un tour** (décision de René, 2026-10-09, verdict Morcar) :
relever un compagnon tombé consomme le créneau d'**action**, comme une attaque. Le héros
peut encore se déplacer avant ou après. `creneauOption('relever')` rend donc `action` ; le
menu ne le propose plus une fois l'action jouée (`a_agi`) ; si une relève périmée arrive
quand même, le résolveur la refuse (« Tu as déjà agi ce tour. ») — la route répond 422 avant
cela, « Option illégale », tant que l'option n'est plus au menu.

**`liberer_captif` est GRATUIT** (décision de René, 2026-10-15 : aucun livret n'impose de coût — *The Frozen Horror*
p. 19, *The Mage of the Mirror* p. 4) : `creneauOption('liberer_captif')` rend `interaction`, comme `ouvrir_porte`.
Le payload change donc d'une valeur, pas de forme : l'option porte `creneau: "interaction"` (elle portait `tour`),
sans `perd_deplacement` ; elle n'est plus enfermée derrière l'action — le menu l'offre encore APRÈS une attaque, et la
manette ne la grise pas (`creneauConsomme()` ne grise `interaction` qu'une fois `a_joue`). La libération ne ferme plus le
tour du héros : il peut ensuite frapper, se déplacer ou « Terminer le tour ».

**`perd_deplacement`** (2026-10-09, décision de René : « garder la règle, mais l'annoncer ») :
toute option `creneau: "action"` porte `perd_deplacement: N`, le nombre de cases que CET
acte fera perdre. `N` est DÉCIDÉ par `ResolveurTour::casesPerduesParAction()`, la formule même
de `marquerCreneau()` : le reliquat `deplacement_restant` si le déplacement est entamé, `0`
sinon (rien entamé, Vague montante — `deplacement_scinde` — active, ou action déjà jouée :
un bonus d'attaque ne confisque rien). Le même chiffre vaut pour toutes les options d'action
d'un menu. La manette affiche « Tu perdras tes N points de déplacement restants si tu agis maintenant » AVANT
le geste ; elle ne recalcule jamais `N`.

⚠ **Correction du même jour.** La condition « déplacement entamé » comparait le reliquat au
total du jet (`deplacement_tour`). Or le tour s'ouvre avec `total × multiplicateur + bonus`
(Vent Véloce ×2, Potion de dextérité +5) : un héros ainsi doublé qui avait fait UN pas
(reliquat 11, total 6) ne perdait jamais son reliquat en agissant. « Entamé » se lit désormais
sur `deplacement_restant` lui-même, posé par la résolution de chaque pas.

**`perd_attaque_supplementaire`** (décision de René, 2026-10-22) : toute option `creneau: "mouvement"`
(`se_deplacer`, `franchissement`, `saut_sables`) porte `perd_attaque_supplementaire: true|false`. Il vaut
`true` quand la SECONDE FRAPPE du héros est EN ATTENTE, c'est-à-dire quand bouger maintenant la lui
fera perdre. La seconde frappe fait partie de la MÊME action que la première : un héros qui a frappé
(`a_agi`) mais n'a pas fini son tour (`a_joue` faux) et a encore `attaque_supplementaire` peut toujours se
déplacer — le déplacement, lui, la consomme. Le champ est présent sur chaque option de mouvement (`false`
compris) et n'apparaît jamais sur une option d'action. Le prédicat est UN seul,
`ResolveurTour::secondeFrappeEnAttente()`, lu par le menu (`MenuMoteur`, qui le publie) et par le
résolveur (`resoudre()`, qui fait perdre la frappe au geste). Il ne dépend PAS de la source de la frappe
armée : Potion d'héroïsme, Potion de rage guerrière, Ambidextrie, Sang qui bout / Coup de grâce / Soif de
sang, Fléau des Orques portent le même drapeau, donc la même règle.
La manette LIT ce champ et ne le recalcule pas : si `perd_attaque_supplementaire` vaut `true`, elle pose la
question « Te déplacer maintenant te fait perdre ton attaque supplémentaire. Continuer ? » AVANT d'ouvrir la
zone de déplacement (`deplacement`) ou d'envoyer le geste (`franchissement`, `saut_sables`). « Non » n'envoie
rien : le menu reste tel quel. « Oui » reprend le geste normal. Avant la première frappe (`a_agi` faux), le
champ vaut `false` : boire → bouger → frapper → frapper reste permis, sans question.
La perte est appliquée au geste RÉSOLU, dans la même transaction que le déplacement : un déplacement refusé
(422) ne fait perdre aucune frappe. Elle s'annonce par `attaque_supplementaire_perdue` (§ annonces).

**Le menu d'une seconde frappe en attente** (2026-10-22, correction du même jour). Tant que la frappe est armée,
le menu n'ouvre que ce que le résolveur accepte pendant elle : le reste du menu (mouvement, `jeter`,
`desarmer_embrasement`, `utiliser_objet`, `ouvrir_porte`, `oracle_salle`, `lacher_souris`, `liberer_captif`, `battre_en_retraite`,
`quitter_donjon`, `attendre`) et les seules options `type: "attaque"` (l'arme, la Furie, le poing nu). Ne sont PAS
offerts : toute option de créneau `action` qui n'est pas une frappe (`frappe_balayee`, `rayon_{direction}`,
`toucher_brasier`, les sorts, la fouille, `relever`…), et, dans `utiliser_objet`, toute entrée `cout: "action"`
(une fois `a_agi`, la liste ne garde que `cout: "gratuit"` ; `entreeChoisie()` refuse ce qui n'est pas listé).
La Potion d'héroïsme n'est pas offerte tant que la frappe est armée (`refusAvantAttaque()`). `menu.situation` dit ce
que le menu offre : « Une attaque supplémentaire vous est offerte ce tour. » seulement si une option `attaque` est
au menu ; sinon « Aucune cible à portée pour ton attaque supplémentaire. », ou la raison du refus
(`raisonAttaqueInterdite()` : héros invisible, voile d'ombre). Un héros Paralysé ou Évanescent garde la phrase
ordinaire du menu. Une potion gratuite (`utiliser_objet`, `cout: gratuit`) se boit sans toucher ni à l'action ni à
la frappe armée : `a_agi` et `attaque_supplementaire` restent tels quels.

⚠ `parametres.cibles` **est la liste blanche** : l'identifiant d'option ne
porte plus la légalité de la cible, donc la valider contre le menu ne la valide
plus. Le résolveur vérifie l'appartenance et répond 422 sinon — sans quoi un
client pourrait viser n'importe quel monstre de la quête, hors portée et hors
ligne de vue.

Autorisations (routes/channels.php) : `groupe.{identifiant}` → le joueur a un
personnage actif dans ce groupe ; `joueur.{id}` → id === joueur connecté.

## Phase marché (doc 04 §5 — au hub uniquement)

La phase vit en cache serveur (comme les menus) ; rien n'est appliqué avant la
confirmation de TOUS les joueurs membres, puis application **atomique** en
transaction. Le MJ IA choisit le profil de lieu ; sans LLM, profil `bourg`.

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| POST | /groupes/{identifiant}/marche | {profil?} | ouvre la phase (422 si pas au hub ou déjà ouverte) — **membre OU table** (bouton sur l'écran de table, même règle que la clôture) |
| GET | /groupes/{identifiant}/marche | — | EtatMarche, ou `{marche: null}` (200) si aucune phase ouverte — sonde de rattrapage à chaque chargement de hub, donc pas de 404 |
| PUT | /groupes/{identifiant}/marche/panier | {achats:[{objet_id,quantite}], ventes:[{inventaire_id}], jetons?:[{personnage_id,nombre}] (classique)} | remplace le panier du joueur, annule sa confirmation |
| POST | /groupes/{identifiant}/marche/confirmation | — | confirme ; si tous confirmés → application + clôture |
| DELETE | /groupes/{identifiant}/marche | — | annule la phase (rien appliqué) — **membre OU table** |
| POST | /groupes/{identifiant}/marche/lever-malediction | {personnage_id} | don de 800 po (bourse COMMUNE ; en mode classique, la bourse du héros MAUDIT — `or` rend alors son solde) qui lève la Malédiction de l'Oracle d'un héros (First Light, lot C) — **membre**, 422 si le héros n'est pas maudit ou si l'or manque. Immédiat, HORS du panier : `{leve, personnage_id, don, or}` + broadcast `.groupe.etat` |

**EtatMarche** : `{profil, multiplicateur, inventaire: [{objet_id, nom, categorie,
rarete, prix, stock}], paniers: [{joueur_id, pseudo, achats: [...], ventes: [...],
confirme, inventaire: [{inventaire_id, personnage_id, objet_id, nom, categorie,
rarete, emplacement, quantite, revente}]}], total_projete, or_courant, bourses}` — le
`inventaire` de chaque panier liste ce que ce joueur peut vendre (héros actifs),
avec le prix de revente M1 déjà calculé. Prix d'achat = prix_base × multiplicateur
du profil (doc 04 §3) ; revente = 50 % du prix marchand courant (M1) ; rareté
`unique` jamais en stock. ⚠ **Une carte de trésor SANS PRIX** (`effet.hors_marche`,
décision de René du 2026-10-16 : « On ne peut pas vendre les potions qu'on trouve
dans les trésors » — *Potion d'héroïsme*, *Potion de force*, *Potion de défense*) — et la **Potion de soin**
(100 po, prix NON SOURCÉ, même drapeau, « la Potion de guérison sourcée, 500 po, reste en vente » — René
2026-10-16) — n'est ni à l'étal, ni dans l'`inventaire` vendable du panier : son achat répond 422 (« n'est
pas proposé par ce marchand »), sa revente 422 (« ne se revend pas »), comme un
artefact. Elle reste trouvable en fouille et se boit. ⚠ **Un PARCHEMIN** (catégorie `parchemin`, René 2026-10-16 :
« on les trouve en fouillant le mobilier ») n'est jamais à l'étal ni dans l'`inventaire` vendable : son achat répond 422
(« n'est pas proposé par ce marchand »), sa revente 422 (« Un parchemin ne se revend pas : on n'en trouve qu'en fouillant
le mobilier. »). Un achat venu d'une phase ouverte AVANT ce changement est refusé à la confirmation (422, « n'est plus à
l'étal : cet objet ne s'achète pas au marché »). Garde-fous à l'application : total ≥ 0, stock, objets
vendus réellement possédés, **capacité de sac** (PV Body max ÷ 2 arrondi
inférieur + bonus_sac de classe — doc 01) respectée pour chaque personnage.

Précisions serveur : stocks de départ playtest par rareté (commun = illimité,
peu_commun = 3, rare = 1) ; chaque ligne d'achat accepte un `personnage_id`
optionnel (un des héros du joueur — son premier par défaut) ; les achats non
consommables vont au **sac**, les consommables s'empilent hors capacité.

Broadcasts canal `groupe.{identifiant}` : `.marche.ouvert` (EtatMarche),
`.marche.maj` (EtatMarche, à chaque panier/confirmation), `.marche.finalise`
({applique: bool}) suivi de `.groupe.etat`.

### Bourse par héros (mode classique, 2026-11-15)

Un groupe classique ne tient pas de pot commun : **l'or vit sur chaque héros** (`personnages.or`), et `groupes.or`
n'y est jamais écrit. Un seul point de passage décide où va et d'où vient une pièce : `App\Partie\Bourses`
(`verser()`, `payer()`, `solde()`), lu par le marché, la fouille, les épreuves, la récompense de quête — testé dans
les deux sens par `BoursesPointDePassageTest`. En campagne, rien ne change.

- **`EtatMarche.bourses`** : `null` pour un groupe à pot commun ; en classique, la liste **déjà décidée**
  `[{personnage_id, nom, or, projete}]` des héros actifs, dans l'ordre du tour — `or` est la bourse, `projete` ce
  qu'il en restera une fois TOUS les paniers appliqués (ventes de ses pièces − achats qu'il reçoit). `or_courant` et
  `total_projete` restent publiés mais valent le pot commun, soit 0 : l'écran lit `bourses !== null`, pas le mode.
- **Qui paie** : le héros qui **reçoit** l'achat (`achats[].personnage_id` ; la manette envoie le héros affiché, à
  défaut c'est le premier héros du joueur). Une vente crédite le héros qui possédait la pièce.
- **`POST …/marche/confirmation`** répond **422** (`errors.achats` : « Or insuffisant : il manque N pièces d'or à la
  bourse de X. ») si un des héros de CE joueur finirait à découvert ; le panier n'est alors pas confirmé. Au pot
  commun ce refus n'existe qu'à l'application, le total dépendant des paniers des autres.
- **La vente d'un jeton de réputation** (lot K6, *Rise of the Dread Moon* p. 5 : « Reputation tokens can be sold
  between quests for 250 gold coins each, which must immediately be used to purchase something from the Underground
  Market. Any excess gold from the sale of the reputation token is lost. This exchange can be done even if a hero cannot
  visit shops between quests. ») — classique seulement. Le panier accepte **`jetons: [{personnage_id, nombre}]`**
  (facultatif ; 422 `jetons` pour un groupe non classique, un héros qui n'est pas au joueur, ou plus de jetons que le
  groupe n'en a, tous paniers confondus). Chaque jeton ouvre un **crédit de 250 po** sur les achats de CE héros dans
  CE panier, dépensé avant sa bourse ; le reste du crédit est **perdu**. « Must immediately be used » : chaque jeton
  doit servir — 422 si les achats du héros ne dépassent pas `250 × (nombre − 1)`. Les jetons ne sont retirés au groupe
  (`groupes.jetons_reputation`, annonce `reputation`, `raison: "marche"`) qu'à l'application atomique des paniers.
  Publié, déjà décidé : **`EtatMarche.reputation`** `{jetons, valeur: 250, restreint}` (classique seulement) et, dans
  chaque `bourses[]`, **`jetons`** (vendus pour lui) et **`or_perdu`** (le crédit qui ne servira pas) ; `projete`
  tient compte du crédit. **`disponible`** (René, 2026-11-19) = `projete + or_perdu` : ce que le héros peut encore
  dépenser dans ce panier (marché restreint : `or_perdu` seul, la bourse ne paie pas). La manette grise le « + » d'un article plus cher que `disponible` (moins l'avance du
  panier local pas encore envoyé).
  - **Marché fermé** (`regles.marche_ferme`) : si le groupe a au moins un jeton, la phase s'ouvre quand même,
    **restreinte** (`reputation.restreint: true`) : aucune vente, et seuls les achats couverts par un jeton
    (`achats du héros ≤ 250 × nombre`) — 422 sinon. Au hub, `groupe.marche_ouvert` vaut alors `true` et
    `groupe.marche_motif` garde le motif, complété de « Seul l'échange d'un jeton de réputation est possible. »
- **`entites[].bourse`** (en quête) et **`groupe.prets[].bourse`** (au hub) : la bourse du héros, un entier en
  classique, `null` au pot commun.
- **`POST /api/groupes/{identifiant}/dons-or`** `{personnage_id, vers_personnage_id, montant}` — un héros donne de
  l'or à un autre héros actif du groupe, **au hub, entre deux quêtes** (René, Q3 : « échange possible entre les
  quêtes »). Même autorisation que le don d'objet : on donne DEPUIS un héros qu'on pilote, VERS n'importe quel héros
  actif ; le receveur n'a rien à confirmer. Répond `{don_or: {montant, de: {personnage_id, nom, bourse},
  vers: {personnage_id, nom, bourse}}}` + broadcast `.groupe.etat`. **422** : `phase` hors du hub ; `montant` pour un
  groupe à pot commun (« l'or y est déjà à tous ») ; `vers_personnage_id` si le receveur est le donneur ou n'est pas
  actif ; `or` si la bourse ne couvre pas (« Il manque N pièces d'or à la bourse de X. »). Point de passage :
  `Bourses::donner()`.
- **`groupe.don_or_ouvert`** (bool, hub) : le don d'or est-il offert à ce groupe — `true` pour un groupe classique,
  `false` au pot commun et en arène. La manette n'affiche « Donner de l'or » que sur ce booléen (`Bourses::donOuvert()`,
  la même garde que la route) ; elle ne teste pas le mode.
- **Or gagné en quête** : à la bourse de celui qui le trouve (fouille, épreuve, potion de transmutation, prime
  Peacekeeper) ; un gain que personne ne fait en particulier (reddition d'un monstre, butin de gabarit) est partagé
  également entre les héros actifs, le reste aux premiers dans l'ordre du tour.

## Mode arène — doublures (lot A1, 2026-11-08, `docs/plan-mode-arene.md` §2)

Le héros n'entre jamais dans l'arène : sa **doublure** y entre — une ligne `personnages` à part entière
(`doublure_de` = id du héros source), créée et supprimée par `App\Partie\Arene\Doublures` seul. Aucune route ne
l'expose encore (elles viennent avec le groupe d'arène, lot A2). Ce qui change dès maintenant pour les routes
existantes :

- `GET /api/moi` → `joueur.personnages[]` ne contient **jamais** une doublure (`Joueur::personnages()`).
- `POST /api/groupes` (`personnage_id`) et `POST /api/groupes/{identifiant}/joueurs` refusent une doublure en
  **422**, avec le message d'un héros qui n'existe pas ou n'appartient pas au joueur.
- `DELETE /api/personnages/{id}` répond **404** pour une doublure.

### Pilote d'un héros — une manette, plusieurs héros (lot M1, 2026-11-13, `docs/plan-mode-classique.md` §5)

Un héros a un **propriétaire** (`personnages.joueur_id`, son compte) et, dans un groupe, un **pilote** : le joueur
qui le joue. `groupe_personnages.pilote_joueur_id` le nomme ; `null` = le propriétaire. Une manette pilote donc
plusieurs héros dans deux cas : un joueur qui a engagé plusieurs des siens (`personnage_ids`), ou le héros d'un
absent qu'on lui a confié. Un seul point de passage : `Groupe::piloteDe()` et `Groupe::herosPilotesPar()`.

- **`GET /menu`, `POST /choix`, `POST /deplacement/apercu`** s'adressent à la manette du **pilote**. Parmi les héros
  qu'elle pilote, c'est celui qui **a la main** qui est servi ; la réponse le nomme (`personnage_id`), la manette
  ne le déduit pas. Le propriétaire d'un héros confié reçoit `menu: null` et un **422** s'il tente un choix.
- **`.menu.propose`** part sur `joueur.{id}` du **pilote**. Une manette n'a qu'**un** menu à la fois : le menu
  d'attente d'un héros hors tour n'est **ni mis en cache ni diffusé** quand un autre héros de la même manette a la
  main.
- **`.reaction.proposee`** et `POST /reaction` : même règle, la manette du pilote.
- **`PUT /api/groupes/{identifiant}/pilote`** `{personnage_id, pilote_joueur_id|null}` — confier un héros (`App\Partie\PilotageHeros::confier()`,
  route `PiloteController::confier`), `auth:joueur`. Réservée **au hub** (422 en quête, comme l'équipement), et **au mode
  CLASSIQUE** « pour le moment » (René, 2026-11-17 : la manette à plusieurs héros est réservée au classique) — un groupe RPG
  reçoit 422 `groupe`. Refusée (422) si :
  le héros n'est pas actif dans ce groupe ; le **demandeur** n'en est ni le PROPRIÉTAIRE ni le PILOTE actuel ; le nouveau
  pilote ne possède ni ne pilote déjà un héros actif du groupe (un joueur étranger au groupe). `pilote_joueur_id: null`, ou
  le propriétaire lui-même, rend le héros à son propriétaire (colonne remise à `null`). Réponse `200`
  `{personnage_id, pilote_joueur_id}` : le pilote **résolu** (le propriétaire quand la colonne est `null`). Une diffusion
  `.groupe.etat` suit, et le journal `systeme` porte `action: "pilote_change"`.
- **`pilote_joueur_id`** (toujours un entier, jamais `null`) est publié par héros dans `entites[]` de `GET /etat`
  (`type: "heros"`), lu d'un seul coup sur le pivot `groupe_personnages` : c'est le pilote résolu, le propriétaire quand la
  colonne est vide.
- **Contrôles du hub** (équiper, donner, forger, entraîner, compétence, potion, faveur, sorts elfiques, mercenaire, compagnon
  offert, **prêt** `POST /pret`, achats et ventes du marché) : le héros visé se choisit parmi `herosPilotesPar()` — les siens
  et ceux qu'on leur a confiés. Un héros confié à un autre joueur n'est donc plus commandable par son propriétaire ; il ne
  peut plus non plus le déclarer prêt (sans quoi la quête ne partirait jamais sans lui). La **lecture** du groupe (`/etat`,
  marché, votes, clôture, snapshots) et l'**appartenance** (`PilotageHeros::estMembre()`) admettent un joueur qui PILOTE OU
  POSSÈDE un héros actif. Restent sur le PROPRIÉTAIRE, volontairement : création, adhésion, retrait d'un personnage.
- **`groupe.prets[]`** (`GET /etat` au hub), **`.prets.maj`** (`POST /pret`) et la réponse `ordre` de `PUT /ordre` :
  chaque entrée est `{personnage_id, nom, classe, pilote_joueur_id, proprietaire_joueur_id, confie, bourse, pret}`, par UN
  constructeur (`EtatGroupe::prets()`) — `bourse` : voir « Bourse par héros ». **`proprietaire_joueur_id`** (entier, jamais
  `null`) : le propriétaire du héros (`personnages.joueur_id`). **`confie`** (bool) : `true` quand le pilote résolu n'est
  pas le propriétaire ; l'écran lit ce bool, il ne compare pas les deux ids.
- **`groupe.pilotes_possibles`** (`GET /etat` au hub d'un groupe CLASSIQUE seulement, depuis le 2026-11-17 ; absent pour un
  groupe RPG) : `[{joueur_id, pseudo}]`, les joueurs à qui un héros
  de CE groupe peut être confié, triés par id. C'est la règle même que `PUT /pilote` applique (`PilotageHeros::confier()`
  refuse tout autre joueur) : elle se calcule UNE fois, `PilotageHeros::pilotesPossibles()`, sur le même ensemble que
  `estMembre()` (les joueurs qui PILOTENT ou POSSÈDENT un héros actif). Le propriétaire y figure — il est membre, et
  « rendre » un héros à soi-même est permis — ; l'écran retire le joueur connecté de la liste qu'il affiche pour SON héros.
  Absent hors hub (et en arène), comme `prets`. Publié dans `.groupe.etat` (diffusion complète), pas dans `.prets.maj`.
  Au hub `entites` est vide : c'est sur ce roster que la manette lit quels héros elle pilote. `pilote_joueur_id` est
  le pilote **résolu**, jamais `null`.
- **`GET /api/moi` → `joueur.heros_pilotes[]`** : les héros **confiés** à ce joueur (actifs dans un groupe, pilotés par
  lui, possédés par un autre), dans **exactement la forme** de `joueur.personnages[]` (sac, sorts, talents, faveurs…).
  Ils n'entrent **jamais** dans `personnages`, qui reste le roster des héros possédés ; `supprimable` y vaut toujours
  `false`. Les décisions de forge de `/moi` (`forgeable`, gratuité) suivent le **pilote**, comme `POST /forge` : le
  nain qu'on m'a confié compte, celui que j'ai confié ne compte plus.
- **Manette (lot M2)** : les héros pilotés par CETTE manette sont, en quête, les `entites[]` de type `heros` dont
  `pilote_joueur_id` est l'id du joueur connecté ; au hub, les entrées de `groupe.prets[]` qui portent ce même pilote
  — jamais `joueur_id`. Le **héros courant** est, dans l'ordre : celui dont le menu reçu (`.menu.propose` /
  `GET /menu`, `personnage_id`) a la main ; sinon celui que le joueur a choisi sur le bandeau (retenu par groupe,
  comme `?perso`) s'il est piloté ici ; sinon le premier piloté. Le **bandeau** n'existe que si la manette pilote plus
  d'un héros, et il se verrouille pendant le tour d'un héros (son menu décide). La fiche vient de `personnages[]` ou
  de `heros_pilotes[]`, fusionnés dans le store. Le « prêt » est envoyé **un héros après l'autre** (`POST /pret` par
  héros piloté) : le serveur réécrit le tableau des prêts en cache, deux écritures simultanées s'annuleraient.

**Qui décide, qui a une part** (2026-11-13). Deux listes, tenues par `App\Partie\PilotageHeros` :

- les **joueurs à la table** (ceux qui pilotent un héros actif) : `POST /marche` ouvre **un panier par joueur à la
  table**, et les `votants` d'un vote sont les joueurs à la table. Le propriétaire absent d'un héros confié n'a ni
  panier à confirmer ni bulletin à rendre ;
- les **propriétaires** (ceux qui possèdent un héros actif, même confié) : `POST /depart` leur est réservé, la part
  du pot se divise entre eux, et la cible d'un vote `retrait_joueur` est un propriétaire ou un joueur à la table.

### Héros d'arène (lot A6b, 2026-11-09)

René, 2026-11-09 : « mettons de côté l'import des personnages de heroquest rpg pour le moment, permettons seulement la
création ou l'utilisation d'un héros déjà créé pour l'arène afin d'intégrer les règles tel que dans le livret ».

- `POST /api/personnages` accepte **`mode`** ∈ `campagne` (défaut) | `arene` (vocabulaire fermé `Personnage::MODES`,
  422 sinon). Un héros d'arène naît **exactement** comme un héros de campagne de la même classe : niveau 1, carte de
  classe, équipement de départ, capacités de carte, aucun talent de grille. La réponse porte `personnage.mode`.
- `GET /api/moi` → `joueur.personnages[]` porte **`mode`** et la DÉCISION **`engageable_campagne`** (bool, `false`
  pour un héros d'arène). La manette ne propose ni « Créer un groupe » ni « Rejoindre » quand elle vaut `false`.
- `POST /api/groupes` (`personnage_id`) et `POST /api/groupes/{identifiant}/joueurs` refusent un héros d'arène en
  **422** : « « {nom} » est un héros d'arène : il n'entre jamais en campagne. » (clés `personnage_id` /
  `personnage_ids`).
- **Seul un héros d'arène se double** : `Doublures::doubler()` refuse un héros de campagne (`RefusArene`). L'import
  d'un héros de campagne est mis de côté, pas abandonné : il reviendra quand René aura tranché ce qu'il garde de ses
  niveaux et talents.
- `DELETE /api/personnages/{id}` : inchangé, un héros d'arène jamais joué se supprime comme un autre.

### Groupe d'arène (lot A2, 2026-11-09, `docs/plan-mode-arene.md` §3, §6)

Un combat d'arène est un `groupes` comme les autres, **`mode = 'arene'`** (vocabulaire fermé `Groupe::MODES`,
défaut `campagne`), lu par `Groupe::estArene()`. Aucune route ne l'ouvre encore (salon et écrans : lot A5) ;
`App\Partie\Arene\GroupesArene` l'ouvre, y **engage** un héros d'arène (sa doublure entre dans le groupe ; une
seule par héros et par combat) et le **purge**.

- **Étapes de campagne fermées** : chacune appelle `Groupe::exigerCampagne(<clé>)` à son point d'entrée et lève
  `App\Partie\Arene\RefusArene` sur un groupe d'arène — jamais un passage en silence. Le registre
  `App\Partie\Arene\EtapesCampagne` les nomme avec ce qui les remplace : squelette et bible, adhésion par code,
  démarrage de quête, habillage, récits, images (quête, hub), montée de niveau, marché, forge, entraînement,
  mercenaires, dons, vote de retraite, clôture, résumé IA, purge de campagne, instantanés et reprise.
  Côté HTTP, toute route `api/*` qui atteint une de ces étapes répond **422**
  `{message, errors: {arene: [phrase]}}` (rendu de `RefusArene`, `bootstrap/app.php`) — par exemple un code d'arène
  collé dans « Rejoindre » d'une campagne : « … est un combat d'arène : l'étape de campagne « rejoindre une campagne
  par son code » lui est fermée. »
- **Purge à double verrou** (`GroupesArene::purger()`) : refuse un groupe dont le mode relu en base n'est pas `arene`,
  et un groupe qui compte une seule ligne `personnages` non doublure (par le pivot ou `groupe_actif_id`) — avant de
  supprimer quoi que ce soit. `ClotureCampagne::purger()` refuse un groupe d'arène ; `partie:purger` route chaque
  groupe vers le bon service.
- **Ménage de secours** : `php artisan arene:nettoyer [--heures=6] [--supprimer]` — inventaire par défaut ; supprime
  les combats d'arène sans activité depuis N heures et les doublures jamais engagées, par les mêmes verrous.

### Le hall et le démarrage d'un combat (lot T1, 2026-11-09, `docs/plan-tournoi-worlds-end.md` §4)

- **Le hall** (`App\Partie\Arene\HallArene`) : la carte FIXE du livret (plan F9528 p. 15), de même forme qu'une carte
  assemblée — une salle centrale de **9 × 8** (René, 2026-11-09), deux **tuiles de départ de 4 × 4** de part et
  d'autre, alignées sur ses rangées 3 à 6 (`spawn_heros` = Challenger à l'ouest, `spawn_monstres` = Defender à l'est,
  16 cases chacune, le front d'abord), deux cases de gravats en roche. Une seule `salle` (toujours découverte, pas de
  brouillard), ni porte ni escalier. ⚠ Écart nommé : au plateau, une tuile ne touche la salle que par sa double porte
  (rangées 4-5) ; notre grille n'ayant de murs qu'en cases, la jonction est ouverte sur les quatre rangées de la tuile.
- **Démarrage** (`App\Partie\Arene\DemarreurArene::demarrer($arene, $defender)`, aucune route avant le lot A5) :
  une `quete` **sans gabarit** (`gabarit_id` devient nullable), le hall en `cartes`, les doublures sur la tuile du
  Challenger, le Defender (ids du catalogue, donnés par l'appelant jusqu'au lot T3) sur la sienne, aux stats du
  catalogue, sans adaptation ni élite, nom d'origine (aucun habillage). Ni instantané, ni narration, ni job d'IA.
  Diffuse `.groupe.etat` et un menu par doublure, comme une quête.
- **Le menu d'un héros en arène** n'offre jamais `fouiller` (la seule fouille du tournoi est celle d'un coffre, lot
  T5), `quitter_donjon` ni `battre_en_retraite` (on gagne ou on tombe ; l'abandon viendra du salon). Le vote de sortie
  rejoint les étapes de campagne fermées (`EtapesCampagne::VOTE_SORTIE`).

### Le salon et les routes d'arène (lot A5, 2026-11-09, `docs/plan-mode-arene.md` §7, §7 bis)

Un combat d'arène se joue sur les écrans existants : la **table** l'ouvre par son code (`POST /api/table`, inchangé)
et la **manette** pilote la doublure (`/manette/{identifiant}?perso={doublure}`). Entre l'ouverture et le premier
round, et après la fin du combat, le groupe est en phase `hub` : les deux écrans y affichent le **salon** au lieu du
hub de campagne.

`EtatGroupe.groupe` porte **`mode`** (`campagne` | `arene`). En arène, le bloc de hub de campagne (prêts, marché,
recrutement, compagnon, faveurs, prologue, départ) **n'est pas publié** ; à sa place, **`groupe.arene`**
(`App\Partie\Arene\GroupesArene::publier()`), toujours présent pour un groupe d'arène :

```json
{
  "combattants": [{"personnage_id": 12, "heros_id": 4, "nom": "Brakka", "classe": "barbare", "joueur_id": 1, "joueur": "rene", "pret": false, "puissance": 4}],
  "defender": [{"monstre_id": 7, "nom_base": "Orque"}],
  "monstres": [{"id": 7, "nom_base": "Orque", "deplacement": 8, "attaque": 3, "defense": 2, "pv_body": 1, "puissance": 3, "abordable": true}],
  "puissance_challenger": 4,
  "puissance_defender": 3,
  "lancement_possible": false,
  "lancement_motif": "Tous les combattants ne sont pas prêts.",
  "resultat": null,
  "bandeau": "Arène — rien ne compte pour la campagne."
}
```

- `monstres` est la **liste blanche** que `PUT …/defender` revalide : les huit monstres que le roster du tournoi
  nomme (F9528 p. 16 — Gobelin, Orque, Squelette, Zombie, Momie, Abomination, Guerrier du Chaos, Gargouille), aux stats
  de notre catalogue — fiches de CATALOGUE, d'où la clé `nom_base` (une figure sur la carte, elle, est nommée par
  `InstanceMonstre::nomAffiche()`). ⚠ Le Fimir, nom de 1989 absent du roster 2021, n'y est pas : retrait écrit
  (`GroupesArene::ROSTER_DEFENDER`).
- **Puissance d'équipe (lot T3, F9528 p. 15-16)**, décidée par `App\Partie\Arene\PuissanceArene`, seul point de passage :
  un héros vaut **1 + les dés de sa meilleure attaque** (arme `des_attaque`, ou sort `des_degats` — le Génie vaut 6),
  un monstre vaut **ses dés d'attaque**. `puissance_challenger` / `puissance_defender` sont les sommes ;
  `monstres[].abordable` dit si l'ajouter garderait le Defender **≤** le Challenger. Le front n'additionne rien.
- `lancement_possible` / `lancement_motif` : la DÉCISION de `GroupesArene::motifLancement()`, le même prédicat que
  `POST …/lancer` — au moins un combattant, un Defender qui ne dépasse pas le Challenger (revalidé : un combattant a
  pu partir), tous prêts, aucun combat déjà joué à rejouer d'abord.
- `resultat` : `null` avant le combat ; après, `{issue: "victoire" | "defaite", quete_id}`.
- `bandeau` : la phrase d'étanchéité, permanente sur les deux écrans (plan §4, T7), décidée ici.

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| POST | /api/arene | {personnage_id} | joueur : ouvre un combat et y engage SON héros d'arène → 201 `{groupe: {identifiant}, doublure_id}` |
| POST | /api/arene/{identifiant}/combattants | {personnage_id} | joueur : engage son héros d'arène (sa doublure) → 201 `{doublure_id}` ; refusé hors salon, ou si ce héros y est déjà |
| PUT | /api/arene/{identifiant}/defender | {monstre_ids: [int]} | membre OU table : compose le Defender d'un coup (1 à 12 figures de la liste blanche, puissance ≤ Challenger, sinon 422) |
| POST | /api/arene/{identifiant}/defender | {monstre_id} | membre OU table : ajoute UNE figure (422 si elle n'est pas `abordable`) → EtatGroupe |
| DELETE | /api/arene/{identifiant}/defender/{index} | — | membre OU table : retire la figure de ce rang → EtatGroupe |
| POST | /api/arene/{identifiant}/pret | {pret: bool} | joueur : marque prête la doublure de ce joueur |
| POST | /api/arene/{identifiant}/lancer | — | membre OU table : démarre le combat (`DemarreurArene`) si `lancement_possible`, sinon 422 avec le motif |
| POST | /api/arene/{identifiant}/rejouer | — | membre OU table : après la fin, des doublures FRAÎCHES remplacent les anciennes, le Defender est gardé, les prêts sont remis à faux |
| DELETE | /api/arene/{identifiant} | — | membre OU table : quitte et purge le combat (`GroupesArene::purger()`) → 204 |

### Palmarès et statistiques (lot A6, 2026-11-09, `docs/plan-mode-arene.md` §5)

- `GET /api/arene/palmares` (joueur) → `{combats: [{id, date, issue, rounds, combattants: [{heros_id, nom, classe}], defender: [nom_base]}]}`, les 20 derniers, du plus récent au plus ancien.
- `GET /api/moi` → les capacités et talents d'un héros d'arène ENGAGÉ dans un combat se lisent sur sa doublure en
  quête — son état de quête ET son corps (PV, sac pour un bouclier requis) (2026-11-12) : le roster les disait
  « Utilisable en quête seulement » pendant que la doublure les jouait.
- `GET /api/moi` → `joueur.personnages[].arene` : `{combats, victoires, ennemis_vaincus: [{nom_base, nombre}]}` pour un héros d'arène,
  `null` pour un héros de campagne. Un ennemi vaincu est crédité au **coup de grâce** (le héros dont la doublure fait
  tomber le dernier PV), compté par **nom de catalogue**, au héros SOURCE. Point de passage unique :
  `App\Partie\Arene\PalmaresArene` (appelé par `MoteurDegats` à la mort, et par `ResolveurTour` à la fin du combat).
- Sauvegarde et page Système (lot A7) ne comptent que les **campagnes** (`groupes.mode = 'campagne'`) et les **vrais
  héros** (`doublure_de IS NULL`) : un combat d'arène ouvert ou purgé ne fait varier aucun compte, ni ne déclenche le
  garde-fou « 0 groupe ».

`GET /api/moi` porte **`joueur.doublures[]`** : les doublures que ce joueur pilote dans un combat d'arène en cours,
même forme que `joueur.personnages[]`. La manette y lit la fiche (sorts, sac) de la doublure qu'elle pilote. Le roster
(`joueur.personnages`) ne contient toujours **jamais** une doublure.

Toutes les écritures diffusent `.groupe.etat`. Sur un groupe de campagne, elles répondent 422 (`RefusArene`). L'état du
salon vit en base : `groupes.arene_defender` (ids du Defender), `groupe_personnages.pret_arene`.

### Les tuiles trophées, première étape (lot T4, 2026-11-09, F9528 p. 13-15)

`App\Partie\Arene\TropheesArene`, seul point de passage ; état durable `quetes.trophees_arene`.

- **Pose** au démarrage : le lot de la p. 14 (crâne blanc, bouclier blanc, bouclier noir, les mêmes « ×2 », deux
  potions +2, une riposte), mélangé, **face cachée** sur les six cases du plan p. 15 ; les trois de trop restent de
  côté.
- **Publication** : `carte.trophees` = `[{x, y}]`, les cases encore couvertes — jamais la tuile (dessinées par la grille,
  table et manette) ; `quete.trophees` = `{cases, challenger: [{tuile, libelle, effet}], defender: [...], elan}`.
- **Ramassage** : en FINISSANT son activation sur la case (héros **ou allié** — « Heroes and allies make up the
  Challenger team », F9528 p. 12 ; décision de René, 2026-11-12), ou sous toute son emprise (monstre) — la tuile est
  révélée et rejoint la réserve de l'équipe. La fin d'une MANŒUVRE du combattant seul ramasse aussi (« son tour »). Annonce `{type: "trophee_ramasse", camp, nom, tuiles: [libellé]}` par
  `TamponAnnonces` (`resultat.annonces_automatiques`).
- **Usage du Challenger** — deux options de menu, gratuites (créneau `interaction`), publiées seulement quand le
  résolveur les acceptera :
  - `trophee_potion` (`type: trophee_potion`) : +2 PV jusqu'au maximum, si une potion est en réserve et le héros blessé ;
  - `trophee_elan` (`type: trophee_elan`, `parametres.tuiles: [{cle, nom}]`, liste blanche) : `POST choix
    {option_id: "trophee_elan", parametres: {cle}}` défausse cette tuile, et la réserve de cases du tour gagne 2.
- **Usage du Defender** (décision de René, 2026-11-09) : une figure blessée qui s'active boit une potion de sa
  réserve (annonce `trophee_potion`, `camp: defender`) ; il ne prend jamais l'élan.
- **Seconde étape (2026-11-09)** — les tuiles de combat, la riposte et la potion « avant de mourir » :
  - **Crâne (Challenger)** : l'attaque du héros est SUSPENDUE après le jet (`resultat.type = "jet_en_attente"`), l'offre
    `reaction_en_attente.action = "trophee_crane"` montre le jet (`des`, `des_adverses`, `touchante`, `defensive`,
    `resume`, comme la Vision du futur) ; `POST /reaction {accepte, personnage_id}` : accepter défausse la tuile et
    ajoute ses crânes au jet RETENU, refuser ou laisser passer la fenêtre reprend le jet tel quel. ⚠ Arbitrage :
    l'offre n'est faite que si la tuile CHANGE l'issue (elle ajoute des dégâts et la cible ne tombe pas déjà) —
    sinon on ne suspend pas l'attaque pour rien. La plus petite tuile utile est proposée (« ×2 » si la simple manque).
  - **Bouclier blanc (Challenger)** : sur un coup de monstre qui blesse, offre `trophee_bouclier` — accepter rend autant
    de points du coup que la tuile a de boucliers, et relève le héros tombé s'il lui en reste.
  - **Riposte (Challenger)** : sur un coup de monstre au contact OU EN DIAGONALE, offre `riposte` portant
    `trophee: "riposte"` — accepter défausse la tuile et frappe l'assaillant (`frapper()`), même à 0 PV.
  - **Potion (Challenger) à 0 PV** : `soins[]` du soin d'urgence porte `{cle: "trophee:potion", type: "potion",
    nom: "Potion de trophée", soin: "2"}`.
  - ⚠ Une seule offre par coup reçu (la règle de toutes nos réactions) : bouclier, sinon riposte, sinon soin d'urgence.
  - **Defender** (René) : bouclier noir dès qu'un coup de héros blesse sa figure ; crâne quand son coup n'est pas déjà
    gagné ; riposte dès qu'une figure blessée est au contact ou en diagonale de son assaillant
    (`resultat.riposte_defender`, l'attaque journalisée et poussée au fil) ; potion avant de mourir (la figure se
    relève à 2 PV au plus). Chaque tuile jouée s'annonce : `{type: "trophee_combat", camp, nom, tuile, effet}`.

### Les coffres du tournoi (lot T5, 2026-11-09, F9528 p. 13, plan p. 15)

Deux meubles « Coffre » du catalogue posés aux cases du plan (`carte.mobilier[]`, publiés comme tout meuble) ;
`tresor_tournoi` et `diagonale` vivent sur l'entrée de GRILLE, lus par le moteur seul — fouillables au contact ou EN
DIAGONALE, « adjacent or diagonal ». ⚠ Ces deux drapeaux ne sont PAS publiés (corrigé le 2026-11-12 : ce paragraphe les
annonçait dans le payload, où rien ne les mettait ni ne les lisait) : la DÉCISION l'est, par l'option de menu
`fouiller_mobilier_<n>` (créneau action), offerte au contact OU en diagonale d'un coffre du tournoi. Elle tire la
table 2d6 du livret au lieu du butin de campagne, puis le coffre quitte le plateau : `{type: "tresor_tournoi", nom, des: [d6, d6], total, issue: "piege" | "objet" | "or", piege?, degats?,
nom_objet?, or?}`. Pièges (2 : −3, 3-4 : −2, 5-6 : −1) au fouilleur ; 7 : une **Hache de bataille en os** dans le sac
de la doublure (elle disparaît avec elle) ; 8-9 / 10-11 / 12 : 100 / 200 / 300 po à la bourse du COMBAT
(`groupe.or` du groupe d'arène), jamais à un héros.

### Le guide de l'arène (2026-11-12, René : « un guide dédié à l'arène »)

`GET /api/guide` (PUBLIC) porte un bloc **`arene`**, lu par l'onglet « Arène » de la page `/guide`
(`/guide?onglet=arene` l'ouvre directement ; les salons Coop et Monster vs Monster et la carte d'un héros d'arène y
renvoient par un lien « Règles de l'arène »). Toutes les valeurs y sont DÉCIDÉES par le serveur depuis les points de
passage du jeu — jamais recopiées dans le front :

```json
"arene": {
  "roster": [{"id", "nom_base", "deplacement", "attaque", "defense", "pv_body", "puissance", "a_distance": bool,
              "emprise": {"l", "h"}}],
  "allies": [{"id", "nom", "deplacement", "attaque", "attaque_distance", "defense", "pv_body", "animal", "puissance"}],
  "puissance": {"heros": "1 + sa meilleure attaque", "plafond_mvm": 60},
  "trophees": {"tuiles": [{"cle", "libelle", "effet", "nombre"}], "cases": 6, "elan": "<TropheesArene::ELAN>",
               "cases_elan": 2, "soin_potion": 2},
  "coffres": [{"de": 2, "a": 2, "issue": "piege", "texte": "Piège explosif : −3 PV au fouilleur"}, …],
  "manoeuvre": {"des_attaque": 2},
  "hall": {"largeur", "hauteur", "cases": [[…]], "trophees": [{"x", "y"}], "coffres": [{"x", "y"}],
           "gravats": [{"x", "y"}], "depart_challenger": [{"x", "y"}], "depart_defender": [{"x", "y"}]}
}
```

- `roster` : le roster du tournoi (`GroupesArene::ROSTER_DEFENDER`, dans l'ordre du livret p. 16), `puissance` par
  `PuissanceArene::duMonstre()` ; `allies` : `GroupesArene::alliesDuCatalogue()`, `puissance` par
  `PuissanceArene::duMercenaire()` — les mêmes listes et valeurs que le salon.
- `trophees.tuiles` : `TropheesArene::TUILES`, `nombre` = occurrences dans `TropheesArene::LOT`.
- `coffres` : `ResolveurTour::TRESOR_TOURNOI` mis en phrases par le serveur (fourchettes 2, 3-4, 5-6, 7, 8-9, 10-11, 12).
- `hall` : la carte FIXE de `HallArene` (même forme de grille que `carte.cases` d'`EtatGroupe`, rendue par la même
  grille), avec ses cases remarquables.
- Le TEXTE des règles (modes, activation alternée, combattant seul, mort, revanche, Monster vs Monster) vit dans
  l'onglet, rédigé à partir de ce contrat ; il ne porte AUCUN chiffre qui ne vienne de ce bloc.

### Monster vs Monster — le salon (lot A9a, 2026-11-12, F9528 p. 16, `docs/plan-mode-arene.md` §4, §7 bis)

« Both sides agree on an equal team power for both sides. Randomly determine which team will be the Challenger team,
and which team the Defender team. The Defender team selects a monster from those available first, and the two teams
proceed to alternate selecting monsters until each team meets the agreed-upon team power. »

Un combat d'arène de **variante** `monstres` (`groupes.arene_variante`, `coop` par défaut). Aucun héros, aucune doublure,
aucune statistique. Un joueur en est membre par `arene_joueurs` (joueur, camp `a` | `b`), sans personnage : `GET /etat`
et les routes de lecture l'acceptent comme un membre.

- `POST /api/arene/monstres` (joueur) → `201 {groupe: {identifiant, …}}` : ouvre le combat, son auteur dans le camp `a`.
- `POST /api/arene/{identifiant}/camp {camp: "a" | "b"}` (joueur) : rejoint le combat dans ce camp, ou en change. Avant
  le tirage seulement.
- `PUT /api/arene/{identifiant}/puissance {puissance: int 1..60}` (membre OU table) : la **puissance convenue**. Avant le
  tirage seulement.
- `POST /api/arene/{identifiant}/tirage` (membre OU table) : le serveur tire au sort quel camp est Challenger, quel camp
  est Defender. Exige la puissance convenue et au moins un joueur dans chaque camp. La sélection s'ouvre, le Defender
  choisit le premier.
- `POST /api/arene/{identifiant}/selection {monstre_id}` (joueur du camp dont c'est le tour) : ajoute un monstre de la
  liste blanche (le roster du tournoi) à son camp. Refusé hors de son tour ou si le monstre dépasse ce qui reste de la
  puissance convenue. Après un choix, la main passe à l'autre camp s'il peut encore choisir, sinon elle reste.
- **Le roster** (`monstres[]`, Coop et Monster vs Monster) : les quatorze entrées du livret p. 16, dans son ordre — les
  trois versions à distance et les trois ogres compris. Une version à distance vaut son attaque STANDARD en puissance
  (« Goblin (Ranged) » 2), comme au roster.
- Publication `groupe.arene` (variante `monstres`) : `{variante: "monstres", bandeau, puissance_convenue,
  tirage_fait, joueurs: [{joueur_id, pseudo, camp}], camps: {a: {role: "challenger" | "defender" | null,
  monstres: [{monstre_id, nom_base}], puissance, restant}, b: {…}}, tour_selection: "a" | "b" | null,
  selection_terminee, monstres: [{id, nom_base, deplacement, attaque, defense, pv_body, puissance, abordable}],
  lancement_possible: false, lancement_motif}` — `abordable` vaut pour le camp dont c'est le tour.
- `lancement_possible` / `lancement_motif` : la sélection close et chaque camp pourvu, `POST …/lancer` (membre OU
  table) démarre le combat. `main` : le camp qui a la main en combat ; `resultat: {gagnant: "a" | "b"} | null`.
  `POST …/rejouer` garde camps et sélection, et rouvre un combat neuf.

### Monster vs Monster — le combat (lot A9c, 2026-11-12, F9528 p. 12-16)

- Le Defender sur la tuile est, le Challenger sur la tuile ouest ; chaque figure porte son camp
  (`entites[].camp_arene` : `a` | `b`). Ni héros, ni trophées, ni coffres (écart nommé : le livret ne dit pas qui les
  ramasse entre deux camps de monstres).
- **Le nom d'une figure porte son camp** (2026-11-12, validation de la PR #2) : `InstanceMonstre::nomAffiche()` rend
  « Gobelin (camp A) » dès que `camp_arene` est posé — donc `entites[].nom`, `initiative[].nom`, `figures[].nom`,
  `cibles[].nom` et chaque annonce (`attaque_mvm.attaquant` / `cible`, `deplacement_monstre.monstre`, `attente_mvm.nom`).
  Le fil écrivait « Gobelin frappe Gobelin ». Sur la grille (table et mini-carte), le jeton porte en plus un badge
  « A » / « B » lu dans `camp_arene`, rien d'autre.
- **Activation alternée** : le camp `main` active UNE figure qui n'a pas joué ce round (`active_ce_round`) — n'importe
  quel joueur du camp. Une figure entamée garde la main jusqu'à « terminer ». Puis la main passe à l'autre camp ; un
  camp à court laisse l'autre enchaîner ; quand tout a joué, le round se referme et le Defender rouvre le suivant.
- `GET /api/arene/{identifiant}/figures` (joueur) → `{main, mon_camp, figures: [{instance_id, nom, x, y, emprise: {l, h},
  pv_body, entamee, peut_deplacer, destinations: [{x, y}], peut_attaquer, cibles: [{id, nom, pv_body, distance,
  des_attaque}]}]}` — vide hors de son tour. C'est la liste blanche. `emprise` (2026-11-12) : les cases couvertes à
  partir de `(x, y)` (un ogre : `{l: 1, h: 2}`), comme `entites[].emprise` — sans elle, le contact d'un ogre semblait
  diagonal. **Chaque destination publiée est atteinte telle quelle** (2026-11-12) : la publication et la marche
  appliquent le même prédicat d'emprise à CHAQUE pas — un Ogre champion se voyait offrir (5,5) et s'arrêtait en (8,4),
  bloqué par un gravat sous sa seconde case. Un tir refusé (cible hors ligne de vue) le dit : « Cette figure n'est pas
  en ligne de vue. » ; une frappe refusée garde « Cette figure n'est pas à portée de frappe. ». Une version « à distance » (Gobelin archer…) vise aussi une figure
  hors contact en ligne de vue, à ses dés de tir ; au contact, elle frappe à 1 dé (Ogre Horde p. 8) — `distance` et
  `des_attaque` le disent déjà, la manette n'a rien à recalculer.
- `POST /api/arene/{identifiant}/geste {instance_id, geste: "deplacer" | "attaquer" | "terminer", parametres: {x, y} |
  {cible_id}}` → `{resultat, menu}`. Un déplacement (son déplacement du catalogue) et une frappe (au contact, en
  diagonale si la figure frappe ainsi), dans l'ordre voulu ; les deux pris, ou « terminer », l'activation se clôt.
  Annonces : `{type: "deplacement_monstre", …}`, `{type: "attaque_mvm", attaquant, cible, cible_id, touches, boucliers,
  degats, cible_vaincue, …}`, `{type: "attente_mvm", nom}`.
- **Fin** : un camp sans figure debout perd ; `quete.etat = 'terminee'`, le groupe revient au salon avec
  `groupe.arene.resultat.gagnant`. Aucune statistique, aucun palmarès.
- **Sorts de Dread** : aucun. Le roster du tournoi (p. 16) ne compte aucun lanceur — il n'y a rien à lancer (René,
  2026-11-12 : « restons avec les règles du livret »).

### Les alliés d'arène (lot A4, 2026-11-12, F9528 p. 12, `docs/plan-mode-arene.md` §2)

« Heroes and allies make up the Challenger team. » Chaque joueur peut engager **un** allié du catalogue, sans coût.

- `PUT /api/arene/{identifiant}/allie {mercenaire_id: int | null}` (joueur authentifié, membre) : choisit (ou retire,
  `null`) l'allié de SON combattant. Seulement au salon ; liste blanche = `groupe.arene.allies` (les alliés recrutables
  du catalogue, `octroi_seul` exclu). Le « prêt » de ce combattant retombe. Réponse : l'état du groupe, comme les autres
  routes du salon.
- Publication : `groupe.arene.combattants[].allie = {mercenaire_id, nom, puissance} | null` et
  `groupe.arene.allies = [{id, nom, deplacement, attaque, attaque_distance, defense, pv_body, animal, puissance}]`.
  La puissance d'un allié vaut **1 + sa meilleure attaque** (contact ou distance), comme un héros ; elle entre dans
  `puissance_challenger` et donc dans `monstres[].abordable` et `lancement_possible`.
- Au lancement, chaque allié choisi naît sur la tuile du Challenger, après les héros (`groupe_mercenaires`, contrôlé
  par le combattant de son joueur). Il disparaît avec le groupe d'arène ; une revanche le recrée.
- **Activation alternée** : un allié est une figure du Challenger, il s'active à SON tour — le Defender répond après
  lui comme après un héros. Le joueur le joue sur sa manette, après son héros (le menu d'allié habituel,
  `GET /menu` → `allie_id`). Un allié dont le héros est tombé ne joue plus (même règle qu'en campagne). Les monstres le
  visent ; il se défend aux boucliers blancs. Ses victimes ne sont créditées à personne (palmarès).
- Un héros qui a encore un allié debout n'est pas un combattant seul.

### Le combattant seul (lot T5, 2026-11-09, F9528 p. 16)

Le dernier combattant debout d'une équipe prend une **manœuvre de base** après chaque activation adverse : se déplacer
jusqu'à son mouvement OU lancer **2 dés d'attaque** contre une créature au contact (en diagonale si son arme le permet).
`ManoeuvreSolo` est le point de passage.

- **Challenger** : son activation du round jouée, il reprend la main après chaque activation du Defender
  (`etat_personnage_quete.manoeuvre_arene = true`, colonne ; `a_joue` levé, action marquée prise). `GET /menu` rend un
  menu **forcé** : `situation` dit la manœuvre, les options sont restreintes à `deplacement`, `attente` (« Passer la
  manœuvre » / « Terminer la manœuvre »), `trophee_elan`, et `{id: "manoeuvre_attaquer", type: "manoeuvre_attaque",
  creneau: "tour", parametres: {arme, cibles: [{id, type, nom, nom_base, distance: false, des_attaque: 2}]}}` — offerte
  tant qu'aucun pas n'est fait (`POST choix` avec `parametres.cible_id`, liste blanche revalidée). Toute autre option est
  refusée (422). Le résultat de la frappe porte `manoeuvre: true` et une volée de 2 dés.
- **Defender** : sa dernière figure, son activation jouée, manœuvre après chaque activation de héros — la frappe à 2 dés
  si un héros est au contact, sinon la marche vers le plus proche. Elle se lit dans `tour_monstres.actions`, avant les
  activations éventuelles.
- Annonce : `{type: "manoeuvre_solo", camp: "challenger" | "defender", nom, geste: "ouverte" | "defender"}`.
- **La lettre du livret** (« In addition to their own turn, they may take a basic maneuver after each opponent's
  turn », F9528 p. 12-13 ; décision de René, 2026-11-12, qui remplace la lecture nommée du lot T5) : le combattant seul
  prend sa manœuvre après CHAQUE activation adverse, **y compris avant d'avoir joué son activation du round** — un héros
  seul face à une figure seule recevait 0 manœuvre quand la figure en prenait une à chaque fois. Une manœuvre ne compte
  pas pour son activation : il la garde (« maintains its activation token »), et la joue ensuite normalement. L'état de
  la manœuvre vit dans `etat_personnage_quete.manoeuvre_arene`, distinct de `a_joue`. Symétrique pour le Defender. Une
  manœuvre n'appelle pas de réponse (« after each opponent's TURN »). Pas de manœuvre pour un héros dont le tour a été
  perdu ce round (Étourdi, gel), ni pour une figure endormie, paralysée, enchaînée ou privée de son tour.
- **Les potions pendant la manœuvre** (René, 2026-11-12) : boire ne coûte pas l'action, donc ce n'est pas un geste de
  manœuvre — le menu forcé offre aussi `trophee_potion` (si le héros est blessé et qu'une potion reste en réserve) et
  `utiliser_objet` restreint aux objets GRATUITS (`cout` ≠ `action` : potions ; jamais l'eau bénite, le cor…). Ni
  l'un ni l'autre ne referme la manœuvre.

### La mort dans l'arène (lot T5, René 2026-11-10, F9528 p. 12)

Aucune option `relever` n'est publiée dans un groupe d'arène, et `POST choix` d'un `relever` y est refusé (422) : un
combattant tombé est hors jeu jusqu'à la fin du combat. Les soins (sorts, potions, réactions) le préviennent et le
relèvent comme en campagne. Ses objets restent dans le sac de sa doublure (pas de ramassage au sol).

### L'activation alternée (lot T2, 2026-11-09, livret F9528 p. 12-16)

- **Le Defender ouvre chaque round** : une figure s'active (au démarrage, `ResolveurTour::ouvrirCombatArene()`, puis
  à chaque ouverture de round). Une figure qui a joué porte son jeton, `instances_monstres.active_ce_round`
  (colonne : état durable du round), remis à `false` à la fermeture du round.
- **Le Challenger active n'importe quel héros** : tout héros debout qui n'a pas joué a la main — `GET /menu` rend un
  menu à **chacun** — jusqu'à ce que l'un d'eux **entame** son activation (premier pas, ou un créneau dépensé). Il la
  garde alors seul : les autres reçoivent `{menu: null}` et leurs `POST choix` sont refusés (422). Une seule
  question pour le menu, le résolveur et la manette : `OrdreDuTour::acteurPour()`.
- **`initiative[].a_la_main`** (bool, héros et alliés ; `false` pour un monstre) : la DÉCISION du serveur
  (`OrdreDuTour::acteurPour()` / `estSonTourAllie()`) — en arène, tous les héros libres l'ont à la fois ; en campagne,
  seul l'acteur courant. La manette (son menu) et la table (le liseré de la figurine) le lisent, sans re-dériver l'acteur
  de l'ordre de la barre.
- **Chaque activation de héros reçoit sa réponse** : une figure du Defender. Quand le Challenger est à court, le
  Defender enchaîne toutes les siennes et le round se referme ; quand c'est le Defender, les héros enchaînent.
- **Une activation de monstre publie TOUT ce qu'elle a fait** (2026-11-12, arène et campagne) : une figure qui marche
  puis frappe rend ses actions **à plat et dans l'ordre** dans `tour_monstres.actions` — `{type: "deplacement_monstre",
  depart, chemin, vers, …}` puis `{type: "attaque_monstre", …}` ; un tireur qui recule puis tire, `repli_tireur` puis
  son attaque. (Pas de composite littéral dans cette liste : `SceneDeTable` n'en lit pas, la scène d'attaque
  disparaîtrait.) Une marche vide (figure déjà au contact) n'est pas publiée. Avant, seule la frappe était rendue : le fil taisait la marche, et le `vers` publié
  différait de la case réelle. Le `vers` du dernier déplacement d'une figure est sa position en base.
- **Aucun instantané** à la fermeture d'un round d'arène.
- **Fin du combat** : le Defender éteint → `quete.etat = 'terminee'`, journal `arene_victoire`, résultat portant
  `arene_victoire: true` ; tous les héros à terre → `quete.etat = 'echouee'` (le verdict de chute de la campagne).
  Dans les deux cas le groupe repasse en phase `hub`, `quete_courante_id` à `null` — l'écran de résultat et la purge
  viennent avec le salon (lot A5).

## Entraînement — +1 à un attribut contre de l'or (au hub uniquement, 2026-11-07)

René : les attributs Body et Mind (les dés des jets de test) ne montaient jamais ; il retient l'entraînement payant,
« seulement +1 par attribut par joueur avec un coût de 500 (on se rend compte qu'on a vite acheté le meilleur
équipement pour nos personnages, car on gagne plus d'or que dans le jeu normal) ». Une décision du projet, aucune
source au plateau : le prix vit dans `App\Partie\Entrainement::PRIX`.

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| POST | /groupes/{identifiant}/entrainement | {personnage_id, attribut: "body"\|"mind"} | **+1** à `attribut_body` ou `attribut_mind` de CE héros, **500 po** prélevées sur la bourse commune (`groupes.or`), **une fois par attribut et par héros** (`personnages.entraine_body` / `entraine_mind`). 422 : hors hub, héros qui n'est pas un héros actif de ce joueur dans ce groupe, attribut inconnu, attribut déjà entraîné, bourse insuffisante. 200 `{personnage: {id, attribut_body, attribut_mind}, or}`. Journal `systeme` `entrainement` `{personnage_id, personnage, attribut, valeur, prix}`. Rediffuse `.groupe.etat` (la bourse a bougé). |

`GET /moi` publie, pour chaque personnage engagé dans un groupe, `entrainement: [{attribut, libelle, valeur, prix,
possible, raison}]` — la DÉCISION (au hub, pas encore entraîné, bourse suffisante), la raison en clair quand c'est non.
La fiche du héros (manette, onglet Fiche) l'affiche sous ses attributs ; le client ne recalcule rien.

## Alliés — mercenaires (doc 14 §3.5 — au hub uniquement)

| Méthode | URL | Corps | Effet |
|---|---|---|---|
| GET | /mercenaires | — | catalogue recrutable : `[{id, nom, type, prix, deplacement, attaque, portee, attaque_distance, defense, pv_body, animal, description, image_url}]` (group-agnostique, comme `/competences`) |
| POST | /groupes/{identifiant}/mercenaires | {mercenaire_id, personnage_id?} | recrute un allié contre l'or de la **bourse commune** (422 si pas au hub, **groupe pas encore Gardien**, **4 mercenaires déjà engagés par ce recruteur**, or insuffisant, 2ᵉ compagnon animal, ou `personnage_id` hors des héros actifs DE CE JOUEUR) — `personnage_id` désigne qui le CONTRÔLERA en quête (chantier 3a) ; absent, le PREMIER héros actif de ce joueur, même patron que `achats[].personnage_id` au marché |
| POST | /groupes/{identifiant}/potions/boire-au-hub | {personnage_id, inventaire_id} | **boit une potion ENTRE DEUX QUÊTES** (Wizards of Morcar, Potion of Charm : « Drink this potion between quests »). 422 hors phase `hub`, pour un héros qui n'est pas actif et contrôlé par ce joueur, ou pour une potion **hors** `MotsClesEquipement::CLES_AU_HUB` (elle se boit en quête, par le menu). Résultat : `{potion: {objet, effets, …}, personnage: {id, nom, rabais_recrutement: {restants, po}}}` ; journal `systeme` `potion_bue_au_hub`. Consomme l'exemplaire comme `boire()`. Rediffuse `.groupe.etat` (la remise restante change `groupe.recrutement`). |

### Compagnon animal OFFERT (*Against the Ogre Horde*, livret F9528 p. 8-9 — René, 2026-10-15)

« Animal allies […] can be recruited **at no cost** […] so long as there are **fewer than
four hero players**. The animal ally must be recruited before the quest begins. » Décision
de René (Q2, 2026-10-02 ; interprétation confirmée le 2026-10-15) : l'animal est proposé
**UNE fois, gratuitement**, à un groupe de **moins de 4 héros**, et il **accompagne le
groupe toute la campagne**. Un animal par groupe (la règle existante), mené comme tout allié
(chantier 3a : dans le tour de son héros-maître, depuis sa manette).

**Quand.** Pas « à la création du groupe » : le fondateur y est SEUL (`POST /groupes`), les
autres rejoignent ensuite par le code — la taille n'est connue qu'au **lancement de la première
quête**, borne du livret (« before the quest begins »). La proposition est donc **ouverte au
hub tant que le groupe n'a JAMAIS lancé de quête**, son existence suivant le nombre de héros
actifs du moment (`App\Partie\CompagnonOffert::ouvert()`) : un quatrième joueur qui arrive la
retire, un départ la rend, la première quête (de n'importe quel état) la ferme. Les campagnes
déjà entamées n'ont donc jamais cette offre.

**Publiée** par `EtatGroupe.groupe.compagnon_offert` (hub) : `null` quand il n'y a rien à
proposer, sinon `{nb_heros, seuil, consigne, animaux: [{mercenaire_id, nom, type, deplacement,
attaque, defense, pv_body, description, image_url}]}`. La `consigne` est écrite par le
serveur ; `animaux` est lu dans le catalogue (`mercenaires.animal`, hors `octroi_seul`/`captif`)
et **EST la liste blanche** que le POST revalide — le client ne re-dérive ni le seuil, ni la
liste, ni « une seule fois ».

**Qui décide : le premier joueur qui touche** (mécanisme du recrutement, pas un vote — un
`VoteGroupe` n'élirait pas le MAÎTRE de l'animal, et ferait attendre tout le monde).

| Méthode | URL | Corps | Effet |
|---|---|---|---|
| POST | /groupes/{identifiant}/compagnon-offert | {mercenaire_id, personnage_id?} | **prend** l'animal pour `personnage_id` (un héros actif DE CE JOUEUR ; absent, son premier héros) qui en devient le maître (`recruteur_personnage_id`). Gratuit : la bourse ne bouge pas. 201 `{recrue: {id, nom, type, animal: true, offert: true, recruteur_personnage_id}, or}`. 422 : offre fermée (déjà tranchée, quête lancée, quatre héros, pas au hub), `mercenaire_id` hors de `animaux` (mercenaire payant, captif, inconnu), héros qui n'est pas à ce joueur, ou un autre joueur a tranché entre-temps (compare-and-set) |
| DELETE | /groupes/{identifiant}/compagnon-offert | {personnage_id?} | **refuse** l'offre, pour tous, définitivement. 200 `{compagnon_offert: "refuse"}`. Mêmes 422 |

Diffuse `.groupe.etat`. Journal `systeme` : `compagnon_offert_pris` `{mercenaire, mercenaire_id,
recruteur_personnage_id, recruteur, texte}` / `compagnon_offert_refuse` `{personnage_id, texte}`.
L'issue est **durable en base** : `groupes.compagnon_offert` (`null` / `pris` / `refuse`).

**`POST /pret`** : **422 `pret`** tant que l'offre est ouverte (`CompagnonOffert::refusDeDepart()`
— même patron que le panier de marché : on ne bloque que celui qui se déclare prêt, un seul
geste d'un seul joueur lève le refus pour tous). Se retirer des prêts n'est jamais bloqué. Le
lancement par la **table** (`POST /quetes`, « Lancer la quête ») n'est pas un « Prêt ! » : il
passe outre et l'offre expire avec le premier lancement — la table confirme avant (voir
`docs/regles/front-manette-et-table.md`).

**L'animal offert** est un `groupe_mercenaires` ordinaire marqué `offert: true`
(`mercenairesRecrutes[].offert`) : mêmes tours, mêmes soins, même purge s'il tombe (il ne
revient pas — « une fois »), mais **exempté de l'entretien de 10 po/quête**
(`FaveursHopekins::reglerEntretien()`) : « at no cost » vaut pour tout son séjour, et sans
l'exemption un groupe à sec le perdrait à la première quête. Il compte pour l'animal unique du
groupe et pour les quatre suivants de son maître. Le snapshot de reprise sérialise `offert`.

⚠ **Le Squelette Hearthkin (First Light, FL-Q p. 6, lot C) partage ce
catalogue SANS jamais y figurer** (`mercenaires.octroi_seul`). Il n'existe
que par l'action du Cor des Hearthkin (`POST .../choix {option_id:
"utiliser_objet", parametres: {cle: "objet:{id}"}}`, catégorie `outil`,
`rarete: unique`) : une action, aucune cible — chaque héros DEBOUT de la
quête (pas celui qui a soufflé seul) place un squelette **Move 8 · Attack 2
· Defend 2 · Body 1 · Mind 0** sur une case de SA propre salle ou de son
couloir ; `recruteur_personnage_id` dit qui le contrôle. Le cor se brise
(perdu à l'usage, redevient trouvable). Depuis le 2026-10-04 (chantier 3a,
ci-dessous) il joue comme n'importe quel allié, **dans le tour du héros qui
le contrôle** — la divergence « phase alliée commune, jamais juste après son
porteur » notée ici avant cette date est **close**. Reste nommée : comme
tout allié de ce projet il n'est jamais la cible d'une attaque de monstre
(« hors périmètre v1 », voir ci-dessus) — `defense` existe sur sa fiche sans
lecteur, comme pour tout mercenaire. `POST /groupes/{identifiant}/mercenaires`
avec son id répond 422.

PNJ **scriptés** (hors roster). Au démarrage de quête ils sont instanciés sur
les cases de spawn restantes, à côté des héros. Réponse :
`{recrue:{id,nom,type,animal}, or}` ; broadcast `.groupe.etat`.

### Départ de la quête — la décision est publiée (2026-10-16, fin de campagne)

`groupe.depart_possible` (bool) et `groupe.depart_motif` (string|null), publiés **au hub seulement** (absents en
quête). Décidés par `DemarreurQuete::refusDeDepart()`, le seul point de passage : `depart_possible: false` quand la
campagne est **gagnée** (boss final vaincu, arc épuisé — `Groupe::victoireFinaleAcquise()`), avec le motif écrit par
le serveur (« La campagne est gagnée (boss final vaincu) : aucune nouvelle quête ne peut démarrer. Clôturez la
campagne. »). La **manette** masque « Prêt pour la quête ! » et la **table** masque « Lancer la quête » ; le motif
s'affiche à leur place. Le client ne redérive ni la victoire ni le motif. Les mêmes motifs refusent `POST /pret`
(422 `pret`) et `POST /quetes` (422 `groupe`) : la décision publiée et le refus serveur ne peuvent pas diverger.

### Statut de Gardien et entretien des mercenaires (chantier 1c, Wizards of
Morcar, livret G1504 p. 8-9, René 2026-10-06)

⚠ **Remplace le modèle décrit plus haut dans les versions antérieures de ce
document** (« consommés en fin de quête ») — **pour TOUS les groupes**, pas
seulement le thème `wizards_of_morcar` :

- **Statut de Gardien** (`Groupe::estGardien()`, publié `groupe.gardien` au
  hub) : le recrutement n'ouvre qu'une fois **2 quêtes achevées**
  (`quetes.etat = 'terminee'`). Calculé en direct, jamais une colonne.
  ⚠ Une campagne déjà en cours garde les mercenaires déjà recrutés AVANT ce
  chantier, quel que soit ce statut — jamais retirés rétroactivement, la
  garde ne porte que sur un NOUVEAU recrutement.
- **4 mercenaires au plus par héros recruteur** (`recruteur_personnage_id`,
  mercenaires `actif`).
- **Les mercenaires RECRUTÉS persistent désormais d'une quête à l'autre**
  (plus de purge à la victoire ni à l'échec) jusqu'à leur mort (`etat:
  'vaincu'`, retiré) — seuls les CAPTIFS scénarisés (`mercenaire.captif`,
  jamais recrutés) restent consommés en fin de quête, comme avant.
- **Entretien : 10 po par mercenaire survivant, prélevé sur la bourse
  COMMUNE à la fin d'une quête RÉUSSIE** (jamais sur un TPK — un échec peut
  encore être défait par `POST /reprise`, qui restaure le snapshot
  `debut_quete` ; facturer un entretien sur un dénouement annulable le
  double-facturerait à la victoire suivante). Payés dans l'ordre d'embauche
  (le plus ANCIEN d'abord) si la bourse ne couvre pas tout le monde ; les
  mercenaires non payés **quittent le groupe** (ligne supprimée — à
  réengager plein tarif, comme un nouveau recrutement). Annoncé : journal
  `systeme` `{action: 'mercenaire_entretien', quete_id, cout_par_mercenaire: 10,
  cout_total, or_restant, payes: [{id, nom}], partis: [{id, nom}]}`, et
  republié au hub sous `groupe.mercenaires_entretien` (même forme) **seulement
  si** `quete_id` est la **DERNIÈRE quête achevée** — sinon `null` : une quête
  sans mercenaire ne relit pas l'entretien de la précédente (2026-10-08). La
  table (écran de hub) et la manette l'affichent en bandeau d'arrivée au hub,
  par le même composant `AnnonceHub` — rendu tel quel, rien recalculé.

### Faveurs de Hopekins Rest (même chantier, livret p. 22-23)

Récompense de quête **séparée, HORS arbre de talents** — une faveur **TENUE** (durée : voir « DURÉE » plus bas ; le choix : « Choix au hub » plus bas) sur la FICHE DU HÉROS (`EtatGroupe.entites[].faveurs` en quête,
`groupe.hopekins` pour le tour de hub en cours), jamais recalculé
depuis autre chose que `personnage_faveurs` (et, pour les faveurs instantanées, le sac). Les CINQ compétences portées :
*Deadeye* (les figures ne bloquent plus la ligne de vue de ce héros pour
tirer/lancer un sort), *Weapon Expert* (+1 dé d'attaque avec le **type d'arme choisi par le
joueur au hub, en recevant la faveur** — voir plus bas ; repli : le premier type d'arme
manié si rien n'a été choisi),
*Healing Hands* (un héros adjacent tombé à 0 PV peut boire UNE potion de
soin DE CE porteur), *Hold the Line* (jet de dé de combat quand un monstre
quitte les 8 cases autour de ce héros au tour de Zargon ; sur un crâne, 1
dégât fixe), *Peacekeeper* (**compté à la mise à mort, PAYÉ à la fin de la quête réussie** — 2026-10-08 : 25 po par monstre que ce héros réduit à 0 PV PENDANT CETTE quête, « at the end of that quest », ce qui tranche l'écart de timing que la version précédente laissait à René). Compteur durable `etat_personnage_quete.monstres_vaincus` (par héros, par quête, repris par le snapshot) ; crédit au seul point de passage `MoteurDegats::infligerAMonstre()` → `FaveursHopekins::compterPeacekeeper()`, braise différée comprise ; versement `FaveursHopekins::reglerPeacekeeper()`, appelé par `ResolveurTour::terminerQuete()` seulement (jamais après un TPK), AVANT l'entretien ; jamais pour un allié, un piège, un sort du Dread ou un sbire. Annoncé au hub : `groupe.peacekeeper` = `{quete_id, or_total, versements: [{personnage_id, nom, monstres, or}]}`, bornée à la dernière quête achevée comme l'entretien ; `null` si personne n'a rien à percevoir.)

Les **QUATRE faveurs mécaniques** du lieu, portées le 2026-10-15 (René) — voir plus bas :
*Mercenary Guild* (`mercenary_guild`), *Dewdrop Inn* (`dewdrop_inn`), *Witch's Hut*
(`witchs_hut`, instantanée), *Arcane Library* (`arcane_library`).

**Forme publiée d'une faveur** (2026-10-08, un seul point de passage
`FaveursHopekins::publier()`) : `{cle, libelle, effet}` — `libelle` le nom de
la carte (ou du lieu), `effet` la phrase en clair (vocabulaire `FaveursHopekins::EFFETS`,
relu à chaque publication). Publiée sur `EtatGroupe.entites[].faveurs` (en
quête, table) **et** sur `GET /api/moi` → `joueur.personnages[].faveurs` (la
fiche de la manette, au hub comme en quête).

**Choix au hub** (René, 2026-10-16 : « Choisissons la faveur au hub si les extensions qui les utilisent sont utilisées » ;
G1504 p. 21 : « each player may select a Boon of Heroism for their hero » ; p. 23 : « At the start of each quest, a hero may
select one location to visit and receive its Boon of Heroism (if available). »). **Le tirage au hasard de fin de quête est
retiré** (décisions du 2026-10-06 et du 2026-10-15) : il n'existe plus.

- **Quelle campagne** : `FaveursHopekins::campagneAvecMorcar()`, le seul prédicat — `BestiaireGroupe::contient('wizards_of_morcar')`
  (bestiaire automatique ou boîtes cochées). Une campagne sans Morcar ne reçoit AUCUNE faveur nouvelle et rien n'est affiché ;
  une faveur déjà TENUE reste tenue (aucun retrait rétroactif).
- **Quel tour** : `FaveursHopekins::tourDeHub()` — le hub (`phase: hub`) qui suit la quête ACHEVÉE la plus récente, une fois
  Gardien (deux quêtes achevées). Le tour se ferme au départ de la quête suivante. **Jamais après la victoire finale**
  (`Groupe::victoireFinaleAcquise()`, 2026-10-16 : ni fenêtre de clôture ouverte, ni arc épuisé après `DELETE /cloture`) —
  ce prédicat unique est lu par `tourDeHub()` (donc par `/moi`, `/etat` et l'annonce) et par `choisirLieu()`, qui refuse
  (`docs/plan-wizards-of-morcar.md` §Exécution (2026-10-16, fin de campagne)).
- **Qui** : CHAQUE héros actif choisit pour SON héros, UNE fois par tour, ou renonce (« may »). La décision est écrite EN BASE
  (`personnage_visites_hopekins` : `quete_id`, `lieu` — `null` = renonce). Rien de ce tour n'est gardé en cache.
- **Liste blanche** : `/moi` → `visite_hopekins: {quete_id, lieux: [{cle, libelle, effet, disponible, motif}]}`. Les neuf lieux,
  dans l'ordre de `FaveursHopekins::TOUTES` ; `disponible` et, quand il ne l'est pas, le `motif` écrit par le serveur (« Tenue par
  Brynn. », « Vous la tenez déjà. », « Réservée aux lanceurs de sorts, à qui il reste un répertoire à prendre. », « La Potion de
  guérison n'est pas au catalogue. »). `visite_hopekins` est `null` quand il n'y a rien à décider (tour fermé, décision prise,
  campagne sans Morcar, héros inactif, aucun lieu ouvert).
- **Un lieu EST la faveur** : il remplace celle que le héros tient (DURÉE, plus bas) — relâche et pose dans la même opération.
  *Witch's Hut* est instantanée (une potion dans le sac, ne relâche rien).

| Méthode | URL | Corps | Effet |
|---|---|---|---|
| PUT | /groupes/{identifiant}/faveurs/lieu | {personnage_id, lieu: string\|null} | le héros visite `lieu` (une clé de `FaveursHopekins::TOUTES`, revalidée contre la liste blanche) ou, avec `lieu: null`, renonce. **Hub uniquement, un seul choix par tour.** 200 `{personnage_id, lieu, detail, faveurs, visite_hopekins}` (`visite_hopekins` relu : `null` après la décision). 422 : hors hub ou tour fermé (`phase`) — **y compris après la victoire finale** (« La campagne est gagnée : Hopekins Rest ne reçoit plus de visite. », 2026-10-16) —, héros qui n'est pas à ce joueur (`personnage_id`), décision déjà prise (`lieu`), lieu hors de la liste blanche (`lieu`, avec le motif en message). Diffuse `.groupe.etat`. Journal `systeme` `visite_hopekins` `{quete_id, personnage_id, personnage, lieu, detail}` — `detail` : ce qui a pris fin et ce que la faveur fait ; `lieu: null` → « … ne visite aucun lieu. ». |

- **Annonce** : `groupe.hopekins` (au hub seulement, `null` hors tour) = `{quete_id, visites: [{personnage_id, personnage, lieu,
  libelle, effet, detail}], en_attente: [{personnage_id, personnage}]}`. `visites` relit le journal `visite_hopekins` de CE tour
  (un lieu, ou `lieu: null` pour un refus) ; `en_attente` liste les héros qui doivent encore choisir. Rendu par `AnnonceHub` sur la
  table et sur la manette. `groupe.faveur_hopekins` (plus bas) ne relit plus que l'historique du journal `faveur_hopekins`.
- **`POST /pret`** : 422 `pret` — « … peut visiter un lieu de Hopekins Rest avant de partir… » — pour CE héros tant que sa visite
  est à faire. La table peut toujours lancer la quête sans passer par `/pret` (comme pour le type d'arme) : le tour se ferme alors
  sans décision pour ce héros.
- **Sous-choix** : *Weapon Expert* et *Arcane Library* gardent leur sous-choix (type d'arme, répertoire, plus bas) ; `/pret`
  reste refusé tant qu'il n'est pas tranché.
- **Repli — campagnes en cours** : la migration `2026_10_16_150000_visites_hopekins_tour_de_hub` pose
  `groupes.hopekins_quete_tranchee_id` sur la quête achevée la plus récente de chaque groupe (son tour est déjà tranché par l'ancien
  tirage) : le choix s'ouvre au hub SUIVANT, jamais en plus d'une faveur déjà tirée. Une faveur tirée avant ce changement reste TENUE.
- **Écarts nommés** : la double quête 7-8 du livret (« may not visit… between quests 7 and 8 ») n'existe pas dans le modèle (une
  quête = une carte, `docs/regles/bestiaire-et-rencontres.md`) : le hub reste ouvert entre toutes les quêtes. La récompense de
  conclusion (G1504 p. 21 : « heroes may visit 2 locations and have a maximum of 2 Boons of Heroism each on all future quests »)
  n'est pas portée : décision de René à prendre.

**DURÉE — le livret** (G1504 p. 22-23 : « At the start of each quest, a hero may select one location to
visit and receive its Boon of Heroism (if available). A hero may only benefit from one boon at a time. » ;
*Mercenary Guild* : « This Mercenary returns to the guild if you ever choose another boon. ») : une faveur est
**TENUE** jusqu'à ce que son porteur en reçoive une **autre**. Recevoir une faveur **relâche** celles qu'il tient
(`FaveursHopekins::relacherFaveursTenues()`, dans la même opération) : leur effet cesse (le mercenaire offert
retourne à la guilde, le +2 PV de *Dewdrop Inn* tombe et le plafond se réconcilie, le répertoire d'*Arcane
Library* sort du livre de sorts). Une compétence relâchée revient au tas : « (1 available) » se lit sur les
faveurs **tenues** par les héros actifs. La durée n'est **pas** « une quête » : le livret ne la donne pas.
*Witch's Hut* est **instantanée** (« Gain 1 Potion… ») : elle ne se tient pas et ne relâche rien. Les lignes
héritées d'avant ce changement (plusieurs par héros) restent en vigueur jusqu'à la prochaine réception, qui les
relâche toutes. Journal `faveur_hopekins` : son `detail` annonce ce qui a pris fin (« Albrecht perd Deadeye. »,
« Albrecht perd Dewdrop Inn. Albrecht revient à 8 PV de Body maximum. ») avant ce que la nouvelle faveur fait.
Aucune clé de payload ajoutée : le hub lit déjà `detail` (`AnnonceHub.vue`).
Qui peut choisir quoi est décidé en UN point, `FaveursHopekins::lieuxPour()` (voir « Choix au hub ») :
les cinq compétences portent « (1 available) » — indisponibles tant qu'un héros actif du groupe la tient ;
*Mercenary Guild*, *Dewdrop Inn*, *Arcane Library* sont **par héros** (la bibliothèque seulement pour un lanceur à qui il
reste un répertoire à prendre) ; *Witch's Hut* est **cumulable** (« Can be gained multiple times ») et n'écrit aucune ligne
de faveur. Le journal des décisions est `visite_hopekins` (voir « Choix au hub »). L'ancien journal `faveur_hopekins`
(`{action, quete_id, faveur, faveur_libelle, personnage_id, personnage, detail}`) ne vient plus que de l'historique ; sa
republication `groupe.faveur_hopekins` ne vaut que pour la DERNIÈRE quête achevée — même garde que l'entretien.

**Les quatre faveurs mécaniques** (René, 2026-10-15 ; livret G1504 p. 23, texte de la carte cité) :

- *Dewdrop Inn* — « Raise your hero's max Body Points by 2 ». `personnage_faveurs` (ligne unique par héros) + le
  plafond passe par `Equipement::apresChangementDeJauges()` / `bonusJauges()`, le point de passage des PV max hors
  montée de niveau : +2 au maximum **et** au courant, la capacité du sac (PV max ÷ 2) suit d'office, le +2 survit
  à un talisman posé puis retiré. **Tenue** : tant qu'elle est la faveur du héros ; la recevoir relâche la ligne,
  le plafond redescend et les PV courants s'écrêtent (même point de passage).
- *Witch's Hut* — « Gain 1 Potion of Healing ». Une **Potion de guérison** (la carte officielle, `Potion of Healing`
  du registre) entre dans le sac (`RangementObjet::ranger()`, hors capacité). **Instantanée** : aucune ligne de
  faveur ; la potion est l'état durable, boissons et Healing Hands la lisent comme toute potion.
- *Mercenary Guild* — « Recruit a Mercenary without paying their cost ». Passe par le recrutement **existant**
  (`POST …/mercenaires`, mêmes garde-fous : hub, Gardien, quatre par héros, animal unique) : seul le **prix** change
  (0, `offert_par_faveur: true` dans `groupe.recrutement.offres[].decisions[]` et `recrue.offert_par_faveur` dans la
  réponse), pour un mercenaire (**pas** un compagnon animal), un seul à la fois. La faveur retient l'allié engagé
  (`personnage_faveurs.parametre` = `groupe_mercenaires.id`) : tant qu'il sert ce héros le droit est consommé ; mort
  ou parti, il se rouvre. **Tenue** : la réception d'une AUTRE faveur renvoie le mercenaire à la guilde (sa ligne
  `groupe_mercenaires` part — « This Mercenary returns to the guild if you ever choose another boon »). La Potion de charme n'est pas consommée par un recrutement offert. **L'entretien de 10 po
  reste dû** (« cost » = le prix d'engagement de la carte ; **décision de René, 2026-10-16** : il reste dû, y compris
  pour l'allié offert par la guilde) : l'allié n'est pas `groupe_mercenaires.offert`, drapeau du
  compagnon animal « at no cost ». La fiche publie `recrutement_offert: bool` sur cette faveur.
- *Arcane Library* — « an additional set of spells that you are eligible to cast ; only for spellcasting heroes ».
  Choix du joueur, au hub, comme Weapon Expert : `faveurs[]` porte `repertoire` (l'élément pris, `null` tant qu'aucun)
  et `choix` — la **LISTE BLANCHE** `[{element, sorts: [nom…]}]`, non nulle seulement dans `GET /moi` et au hub tant
  qu'il reste à choisir. La liste est `MoteurSorts::repertoiresSupplementaires()` : pour un lanceur, les trois
  répertoires optionnels (`protection`, `detection`, `tenebres`) ; pour le Magicien et l'Elfe, en plus les écoles
  élémentaires qu'ils ne connaissent pas ; jamais un répertoire déjà connu. Le répertoire pris est ensuite un
  répertoire comme un autre (remplaçable au hub, `PUT …/sorts-repertoire`) TANT QUE la faveur est tenue ; une
  AUTRE faveur reçue le retire du livre de sorts. Écart nommé et CONSIGNÉ (René, 2026-10-16) : le répertoire
  *elfique* (3 sorts parmi 8) n'est pas offert — la carte ne le nomme pas (« an additional set of spells that you
  are eligible to cast »), et les trois répertoires nommés par le livret (Protection, Detection, Darkness, p. 10)
  sont ceux qu'elle ouvre aux lanceurs.

| Méthode | URL | Corps | Effet |
|---|---|---|---|
| PUT | /groupes/{identifiant}/faveurs/arcane-library | {personnage_id, element} | attache les 3 sorts de l'élément (`personnage_sorts`) et écrit `personnage_faveurs.parametre` (EN BASE) = l'élément, définitif. **Hub uniquement.** 200 `{personnage_id, element, sorts: [nom…], faveurs}`. 422 : hors hub, héros qui n'est pas à ce joueur ou sans la faveur, choix déjà fait, `element` hors de la liste blanche. Journal `systeme` `faveur_repertoire_choisi` `{personnage_id, personnage, faveur, element, sorts}`. **`POST /pret` : 422 `pret`** pour CE héros tant qu'il porte la faveur sans répertoire choisi et qu'il en a un à prendre. |

**Weapon Expert — le joueur choisit son type d'arme** (René, 2026-10-15 ; livret G1504
p. 22-23 : « Select a type of weapon […] when you acquire this Boon »). La faveur et son
porteur restent tirés au hasard ; le type d'arme se choisit **au hub**, dès que la faveur est
reçue (fin de quête réussie → hub), par le joueur du héros :

- `faveurs[]` (`FaveursHopekins::publier()`) porte, pour `weapon_expert` seulement :
  `specialite` (le type choisi, sous son nom d'armurerie, `null` tant qu'aucun n'est lié) et
  `choix` — la **LISTE BLANCHE** du choix à faire, `[{objet_id, nom, des_attaque}]`, ou `null`
  quand il n'y a rien à choisir. `choix` n'est non nul **que dans `GET /moi` et que pour un héros
  au hub** (`EtatGroupe.entites[].faveurs` porte `specialite` mais toujours `choix: null`) : la même décision que le PUT
  applique, le client n'a ni la phase ni le catalogue d'armes à connaître. La liste est lue
  dans le catalogue : les armes d'**armurerie** (ni artefact `unique`, ni copie en os) que le
  héros **peut manier** (`Equipement::estAccessible()`).
- **« Un type » = `Equipement::typeDArme()`** : l'arme elle-même, ou l'arme ordinaire qu'elle
  est (`est_une` : le Fléau des Orques est une épée courte), ou dont elle est la copie en os
  (`os_de` : la hache de bataille en os est une hache de bataille).

| Méthode | URL | Corps | Effet |
|---|---|---|---|
| PUT | /groupes/{identifiant}/faveurs/weapon-expert | {personnage_id, objet_id} | écrit `personnage_faveurs.parametre` (EN BASE) et le **fige** (« when you acquire »). **Hub uniquement.** 200 `{personnage_id, objet_id, specialite, faveurs}`. 422 : hors hub, héros qui n'est pas à ce joueur ou sans la faveur, choix déjà fait, `objet_id` hors de la liste blanche (artefact, copie en os, arme interdite à la classe, inconnu) |

Diffuse `.groupe.etat` (chaque manette relit `/moi`). Journal `systeme` `faveur_arme_choisie`
`{personnage_id, personnage, faveur, arme}`. **`POST /pret` : 422 `pret`** pour CE héros tant
qu'il porte la faveur sans type choisi **et** qu'une liste est possible (un seul héros bloqué,
et il suffit qu'il choisisse).

**Repli — une faveur sans choix reste jouable** (acquise avant ce changement, ou dont le
joueur n'a rien choisi parce que la table a lancé la quête sans `/pret`) : le **premier type
d'arme dont le héros frappe devient sa spécialité** (l'ancien comportement), jamais « aucun
bonus ». Une faveur que l'ancien code avait liée à une arme PRÉCISE garde ce lien, **élargi à
tout son type** (une épée courte liée vaut désormais pour toutes les épées courtes).

**Fil de combat** (2026-10-08) : les deux effets qui se déclenchent pendant
une action se disent, en direct comme à la reconnexion. Peacekeeper : journal
`combat` `{type: 'faveur_peacekeeper', action: 'peacekeeper', personnage,
monstre, vaincus_quete, or_en_attente: 25}` (rien n'est encaissé à la mise à mort), et le résultat de l'action le porte dans
`faveurs_declenchees: [même forme]` (`App\Partie\TamponFaveurs`, vidé à
l'entrée et à la sortie de `ResolveurTour::resoudre()`, comme
`charges_depensees`). Hold the Line : `{type: 'faveur_hold_the_line', action:
'hold_the_line', personnage, monstre, face, touche, degats, pv_body_apres,
vaincu}` dans les actions du tour des monstres. `JournalCombat` rend les deux
types (un crâne, un raté, une mise à mort). La braise différée garde son
auteur sur `instances_monstres.degat_differe_personnage_id` (colonne durable,
`null` quand elle est éteinte) pour créditer Peacekeeper quand elle achève la
cible.

### Sir Ragnar — captif de Wizards of Morcar (même chantier)

Même gabarit que Gothar (mission « secourir », voir plus bas) : carte
sourcée M7 A3 D5 B6 Mi2, aucune capacité. Catalogué `Sir Ragnar (Wizards of
Morcar)` — nom **distinct à dessein** du « Sir Ragnar » déjà seedé comme
monstre boss de *Rise of the Dread Moon* (`App\Models\Monstre`, table
différente, aucun conflit technique, collision purement narrative entre
deux boîtes Hasbro).

### Un allié est joué par SON JOUEUR (chantier 3a, 2026-10-04)

**Décision de René, qui remplace la « phase alliée dédiée » décrite plus
haut dans les versions antérieures de ce document** : un allié (mercenaire,
compagnon animal, ou captif libéré — §« Mission "secourir" » ci-dessous) ne
joue plus dans une phase à part après tous les héros. Il joue **dans le tour
du héros qui le contrôle** (`recruteur_personnage_id`), **juste après lui**,
depuis **la manette de ce même joueur** — un SECOND menu, pas un second
personnage : `GET /menu` et `.menu.propose` restent la même route et le même
événement, sur le canal `joueur.{id}` du CONTRÔLEUR, mais quand c'est le tour
de son allié la réponse porte en plus `allie_id` (non-null) à côté de
`personnage_id` (qui reste l'identité du HÉROS, pour l'auth — c'est toujours
sa manette). Le menu de l'allié ne porte que le **déplacement** et l'**attaque**
— **ni porte, ni potion** (Ogre Horde p. 9) : sans monstre en vue, il peut
donc se déplacer ou passer son tour, rien d'autre. Les cibles/destinations
légales sont déjà décidées par le serveur, jamais recalculées côté client :
- `type: "deplacement_case_allie"` (id `se_deplacer_case_allie`, 2026-10-17) :
  **le déplacement LIBRE de l'allié**, sur la carte. `parametres.portee` = sa
  vitesse (la `deplacement` de SA carte de mercenaire, en POINTS : le terrain
  compte comme pour un héros ; pas de dé, un allié n'a pas de jet de déplacement).
  `parametres.destinations` = `[{x, y, cout}]` : toutes les cases où il peut
  S'ARRÊTER ce tour, avec leur coût. Calculée par
  `App\Partie\DeplacementHeros::destinationsAllie()` — la MÊME grille de passage
  que le héros (`DeplacementHeros::grilleAllie()`) et le même refus d'arrêt
  (`refusArret()`) : il traverse héros et alliés sans jamais s'y arrêter, ne
  traverse ni monstre, ni meuble, ni mur, ni terrain qui l'interdit, et **ne
  franchit JAMAIS le brouillard** (une salle non révélée n'est ni destination,
  ni passage). Pas de détour autour des pièges : un allié n'en déclenche aucun
  (`MoteurPieges`, scope assumé). `POST /choix {option_id: "se_deplacer_case_allie",
  parametres: {x, y}}` : le résolveur revalide `(x, y)` contre `destinationsAllie()`
  recalculée sur l'état présent, et refuse une case hors liste (422, « Destination
  illégale ») sans rien dépenser. **Un seul déplacement par tour** (`a_deplace`),
  pleine vitesse, sans reliquat. La manette ouvre la MÊME feuille que pour le héros
  (`DeplacementSheet`), partie de la case de l'allié. Son aperçu,
  `POST deplacement/apercu {x, y}`, rend le trajet DE L'ALLIÉ tant que le menu
  courant porte `allie_id` (`pieges: []`, `traverse_roche: false` : un allié ne
  déclenche rien).
- `type: "deplacement_allie"` (id `se_deplacer_allie`) : `parametres.destinations`
  = `[{cle: "vers:{instance_id}", nom: "Approcher <monstre>"}]`, une entrée
  par monstre que l'allié peut rejoindre — un RACCOURCI vers un ADVERSAIRE à
  approcher (le déplacement libre est `se_deplacer_case_allie`) ; choisi par le
  joueur, comme l'ancien pilotage automatique. ⚠ **Offerte seulement si l'approche
  ABOUTIT** (2026-10-09, `App\Partie\ApprocheAllie`, lu aussi par le résolveur) :
  une case au CONTACT du monstre où l'allié peut S'ARRÊTER (ni figure, ni terrain
  qui l'interdit — une case prise par un héros ne compte pas), atteignable, et où
  il avance réellement. Un monstre dont tout le contact est pris n'apparaît pas ;
  une destination forgée est refusée (422, « Destination illégale »).
  `POST /choix {option_id: "se_deplacer_allie", parametres: {cle}}`. Son trajet
  passe par la MÊME grille que le déplacement libre, brouillard compris (avant
  2026-10-17 l'approche ignorait le brouillard).
- `type: "attaque"` (id `attaquer_allie`) : `parametres.cibles` = la même
  forme qu'une cible de héros (`{id, type: "monstre", nom, nom_base,
  distance}`) — adjacentes, ou visibles en ligne de mire pour un allié à
  distance. `POST /choix {option_id: "attaquer_allie", parametres:
  {cible_id, cible_type: "monstre"}}`.
- `type: "attente_allie"` (id `attendre_allie`) : termine son tour sans agir.

Chaque option consomme son créneau comme un héros (`a_deplace`/`a_agi` sur
`groupe_mercenaires`), et son tour ne se termine que sur `attendre_allie` —
jusque-là, un second appel peut encore déplacer PUIS attaquer. Un second
DÉPLACEMENT (approche ou case) est refusé en 422 tant que `a_deplace` est posé
(2026-10-17 : le résolveur le garde désormais lui-même, pas seulement le menu). Le résultat
d'un tour d'allié a la MÊME forme qu'avant (`type: "attaque_allie"` /
`"deplacement_allie"` / `"attente_allie"`, `allie_id`, `mercenaire_id`) —
mais il n'est plus NICHÉ sous `resultat.tour_allies.actions` : c'est
désormais le résultat **top-level** d'un `POST /choix` à part entière, celui
de l'allié. ⚠ **`resultat.tour_allies` a disparu** avec la phase dédiée ;
`resultat.tour_monstres.actions` reste (la phase des monstres, elle, n'a pas
changé).

⚠ **Contrôleur TOMBÉ : décision nommée, jamais un allié qui bloque le
tour.** Le serveur ne suit la présence d'aucun JOUEUR (seul le narrateur a un
heartbeat, `table:active:{id}`) — « absent » n'est donc observable, pour
cette règle, qu'à travers « tombé » (0 PV Body). Un héros tombé est sauté par
l'ordre d'initiative (`OrdreDuTour::acteurActif()`), **lui et l'allié qu'il
contrôle** : l'allié n'agit pas ce round (il attend), jamais un transfert de
contrôle à un autre joueur. Dès que son héros se relève, l'allié reprend son
tour normal au round suivant, juste après lui. → `docs/regles/combat-et-tour.md`

**Décision publiée (2026-10-08).** Le front ne calcule plus la disponibilité :
**`groupe.recrutement_ouvert`** (bool, hub, 2026-11-14) : le recrutement est-il OUVERT à ce groupe — la réponse du
registre des étapes (`EtapesCampagne`, par `Groupe::etapeOuverte()`), la même garde que `POST /mercenaires`. `false`
pour un groupe **classique** : `groupe.recrutement` vaut alors `null` et la manette n'affiche pas le panneau
« Recruter un allié ». Elle ne teste jamais le mode elle-même.

`EtatGroupe.groupe.recrutement.offres` publie, au hub, pour CHAQUE allié non
octroyé seul et CHAQUE héros actif du groupe, `{personnage_id, nom, prix,
prix_catalogue, rabais_po, offert_par_faveur, recrutable, motif}` — `prix` est ce que ce héros paie
RÉELLEMENT (remise de Potion de charme comprise, ou **0** quand la faveur *Mercenary Guild* lui
offre ce recrutement : `offert_par_faveur: true`, `rabais_po` = le prix catalogue), `recrutable` la décision,
`motif` la phrase du serveur quand elle est négative (`null` sinon). Un seul
point de passage, `App\Partie\RecrutementHub` : le POST `…/mercenaires` applique
la MÊME décision (premier motif = 422, sous la clé `groupe` / `personnage_id` /
`mercenaire_id`) et débite le `prix` publié. La manette envoie `personnage_id`
(son héros, celui dont elle affiche la ligne). La table liste les renforts
embauchés (`groupe.mercenaires`).

Dans **EtatGroupe.entites** (en quête), un allié posé apparaît avec `type:'allie'`
(`{id, nom, x, y, pv_body, pv_body_max, animal, image_url, des_attaque, des_defense}` —
les dés pour la fiche de stats ouverte depuis la barre d'initiative). **Au hub** (carte absente, donc
hors `entites`), les recrues actives sont exposées dans le préambule sous
`groupe.mercenaires: [{id, mercenaire_id, nom, type, animal, pv_body,
pv_body_max, image_url}]` (mis à jour en direct par `.groupe.etat` après un recrutement).

**Illustration des alliés (René, 2026-10-01 : « des illustrations pour les
alliés quand ils font des actions »).** `image_url` vient de
`BibliothequeImages::urlMercenaire()` — `catalogue/mercenaires/{id}-{slug}`,
emblème SVG `allie` (le buste du camp des héros) en repli, jamais `null` pour un
allié. L'action `attaque_allie` porte désormais `mercenaire_id` et `allie_id`
(`groupe_mercenaires.id`) : la scène de table (`scenes[].acteurs[]`) illustre
l'attaquant par **son** image, avec **ses** PV — elle montrait jusque-là le
portrait du héros qui contrôle l'allié, sous le nom de l'allié. Elle porte aussi
les **faces des dés** (`faces_attaque`, `faces_defense`, `face_touchante`,
`face_defensive`, `ResultatAttaque::pourJournal()`, comme une attaque de
monstre) : la scène d'un allié n'affichait aucun dé.

**`attaque_monstre.diagonale: true` (2026-11-06)** — le coup part d'une case DIAGONALE à sa cible : seul un monstre `attaque_diagonale` le peut (l'Assassin, « Each Assassin may attack diagonally »). Décidé par le moteur (`ResolveurTour::enDiagonale()`, cible héros ou allié), absent sinon. Le fil l'écrit (« … touche Sylvan en diagonale (−2 PV) »), la scène de table le met en sous-titre (« En diagonale — une capacité de ce monstre ») : le contact est orthogonal partout ailleurs, et un coup venu du coin sans explication s'est lu comme un bug en partie réelle.

**Deux attaques par tour (Ours polaire de guerre, 2026-10-04).** Une
`attaque_monstre` peut porter `mode: "deux_attaques"` et `repartition` :
`"une_cible"` = **une seule** action dont la volée compte le **double** des dés
d'attaque contre **un** jet de défense (« only 1 defend roll against that monster
per turn », Frozen Horror p. 9) ; `"deux_cibles"` = **deux** actions (`coup` 1
et 2) dans un `actions_composites`, une par héros au contact. Remplace
`mode: "massive" | "double"` (capacité `choix_attaque`, retirée).

**Les monstres attaquent les alliés (René, 2026-10-04).** Un monstre vise la
figure **la plus proche**, héros ou allié (à distance égale, le héros) ; un
archer, la plus **faible** en vue, allié compris. L'attaque sur un allié est
une action `attaque_monstre` dont la `cible` porte `{type: "allie",
allie_id, mercenaire_id, nom}` au lieu de `personnage_id`, plus
`pv_body_apres` et **`allie_vaincu`** (bool) : à 0 PV, l'allié passe
`vaincu`, quitte la carte et disparaît de `groupe.mercenaires` et de
`initiative`. L'allié se défend avec **ses** dés aux boucliers **blancs**,
comme un héros (errata 2021). La scène de table le montre en `defenseur`,
avec son image et ses PV. ⚠ Les capacités spéciales (étreinte, frappe de
zone, choix tactique, vol, accroche) et les sorts de Dread visent encore les
**seuls héros** — limite nommée.

### Mission « secourir » (chantier 3b, 2026-10-04 ; DEUX MODES depuis le
chantier « captifs-jetons », 2026-10-05)

Nouveau type d'objectif de quête (`quete.objectif = "secourir"`, voir
§« Objectif de quête » plus haut) : un **captif** sourcé (Gothar, *The Frozen
Horror* p. 19/37 ; le Prospecteur et la Princesse Millandriel, *The Mage of
the Mirror* p. 4) est posé dans la salle-objectif de la quête à
l'assemblage, comme un coffre. Il apparaît dans `EtatGroupe.entites` avec
`type: "captif"` (`{id, nom, x, y, pv_body, pv_body_max, image_url}` — pas de
dés d'attaque/défense, il ne se bat pas), **caché tant que sa salle n'est pas
découverte** (même garde que les monstres dormants). `quete.objectif_libelle`
nomme le captif dès qu'il est posé (« Retrouver Gothar et le ramener vivant à
l'escalier. »).

Un héros à son contact voit l'option `type: "liberer_captif"` (id
`liberer_{allie_id}`, `parametres.allie_id`) — GRATUITE depuis le 2026-10-15
(`creneau: "interaction"` : ni déplacement ni action, voir « `creneau` »). `POST /choix {option_id: "liberer_{id}"}` le libère :
le résultat porte `{type: "captif_libere", personnage, allie, allie_id,
mercenaire_id, mode: "figurine"|"escorte"}` — **la DÉCISION publiée côté
serveur**, jamais à re-dériver de `allie_id`. Deux profils, deux devenirs :

- **figurine** (Gothar) : `groupe_mercenaires.etat` passe de `"captif"` à
  `"actif"`, `recruteur_personnage_id` = ce héros, et il rejoue désormais
  comme n'importe quel allié (§ ci-dessus) — plus jamais sous
  `type: "captif"` dans `entites`, il bascule sous `type: "allie"`.
- **escorté** (le Prospecteur, la Princesse Millandriel — tuiles SANS carte,
  « acts as an ally and is controlled by the hero who finds him/her »,
  *Mage of the Mirror* p. 4) : `etat` passe à `"porte"`. Jamais une
  figurine : il disparaît purement et simplement de `entites` (ni
  `"captif"`, ni `"allie"` — aucun tour, aucune case, aucune cible pour les
  monstres). Il **se voit sur le héros qui le porte** : l'entité
  `type: "heros"` de ce héros porte désormais `captif_porte: {id, nom,
  image_url}` (`null` sinon) — rendu identique table et manette.
  ⚠ **Si ce porteur tombe** (quelle qu'en soit la cause), le captif est
  **REPRIS** — « monsters take the prospector to room D » (p. 23,
  généralisée à Millandriel) : `etat` revient à `"captif"`, SUR SA CASE
  D'ORIGINE (jamais déplacée depuis sa pose), `recruteur_personnage_id`
  redevient `null`. **Jamais un échec de quête** — à libérer de nouveau,
  comme au premier donjon. Annoncé (`{type: "captif_repris", personnage:
  "<nom du porteur déchu>", allie, allie_id, mercenaire_id}`), vérifié et
  journalisé à la fermeture du round (`ResolveurTour::ouvrirNouveauTour()`,
  même round-boundary que la détection de TPK) — le payload remonte sous
  `resultat.tour_monstres.actions` (round qui enchaînait une phase de
  monstres) ou `resultat.ouverture_de_tour` (round sans monstre, mais où le
  porteur est quand même tombé — piège, terrain…). ⚠ **Depuis le 2026-10-09,
  `resultat.ouverture_de_tour` porte TOUTES les annonces d'ouverture d'un round
  sans monstre** (captif repris, `rupture_sort_dread`, `tour_perdu`,
  `regain_corps`, `phase_rejouee`) — renommée de `captifs_repris` le 2026-11-29 (lot E4, remarque 5), dont le nom mentait — et le fil de combat la lit comme
  les phases de monstres (`JournalCombat::actionsDuTour()`). Avant cette date
  personne ne la lisait : ces annonces étaient muettes dans tout round où le
  groupe n'avait plus de monstre.

`quete.objectif_accompli` vaut `true` dès qu'il est **libéré, vivant, ET
ramené à l'escalier d'entrée** (chantier escalier-entrée, 2026-10-05 —
§« Escalier d'entrée et sortie du donjon » plus bas ; la sortie DU DONJON
elle-même suit ensuite le vote ordinaire, comme tout autre objectif) ;
`false` tant qu'il est captif, ou libéré mais pas encore à l'escalier. En
mode **escorté**, c'est le PORTEUR qui doit se tenir sur l'escalier — le
captif lui-même n'a pas de case à atteindre. **S'il meurt** (mode figurine
seulement — un captif escorté n'a pas de PV à perdre, il ne peut qu'être
REPRIS, jamais tué), la quête **échoue immédiatement**, même verdict et même
cérémonie qu'un TPK (retour au hub, alliés consommés, snapshots conservés
pour `/reprise`) : « escort the Barbarian… If the Barbarian dies, Gothar is
automatically captured » (Frozen Horror p. 19), généralisé à toute mort du
captif désigné — mais uniquement quand ce captif EN A (mode figurine).

⚠ **Simplification nommée** : la mission n'est pas filtrée par thème de
bestiaire (un captif de n'importe quel profil peut apparaître, habillé par
l'IA, dans un donjon d'un autre thème que le sien) — inchangé par ce
chantier. → `docs/regles/combat-et-tour.md`, `docs/regles/exploration-et-fouille.md`

### Escalier d'entrée et sortie du donjon (2026-10-05)

Chaque quête pose désormais un **escalier en colimaçon 2×2** dans sa salle de
départ (salle 0) — le repère du plateau d'origine, posé par
`AssembleurCarte::placerEscalier()` sur un bloc de sol intérieur, hors case de
porte, le plus proche du centre de la salle. **TRAVERSABLE** (on s'y tient,
contrairement au mobilier bloquant ou à un mur de glace) : il ne retire
aucune case libre à la salle — « connecté n'est pas jouable » tenu PAR
CONSTRUCTION. Toujours visible (la salle 0 est tenue pour découverte dès le
départ).

- **EtatGroupe.carte** gagne `escalier: {x, y, l: 2, h: 2} | null` — `null`
  sur une carte assemblée AVANT ce chantier (campagne EN COURS dans la vraie
  base), ou en repli défensif si la salle de départ ne contenait aucun bloc
  2×2 valide (jamais atteint avec le plancher actuel des tuiles, 2×3 minimum).
- **On ne quitte le donjon QUE tous réunis dans la SALLE DE DÉPART** (la salle
  qui contient l'escalier ; décision de René du 2026-10-10 après le verdict
  Jungle, qui remplace « tous sur l'escalier » du même jour et « un seul sur
  l'escalier » du 2026-10-05) : `quitter_donjon` n'est offert que lorsque
  **tous les héros debout** sont dans cette salle, en plus des conditions déjà
  en vigueur (objectif accompli ou donjon vidé, pas de vote déjà ouvert). Les
  héros **tombés** (mode Story) ne bloquent pas. Un seul point de passage
  (`Quete::rassemblementDepart()`, salle trouvée par `Salles::indexDe()`), lu par
  le menu, par `ResolveurTour::resoudreQuitterDonjon()` (422 « Rejoignez la salle
  de départ pour quitter le donjon — il manque : … ») et par le payload.
- **`quete.sortie`** (publié par le serveur, jamais recalculé par le client) :
  `ouverte` (objectif accompli, ou donjon vidé quand cela suffit),
  `salle_depart_requise` (`false` sur une carte sans escalier : repli),
  `rassemble` (tous les héros debout y sont), `absents` (noms des héros debout
  hors de la salle), `consigne` (phrase prête à afficher, **non nulle seulement
  si la sortie est ouverte ET que quelqu'un manque** ; la même est ajoutée à la
  `situation` du menu), `consigne_extraction` (mission « secourir » : « Amenez Gothar sur
  l'escalier d'entrée. » tant que le captif libéré n'est pas sur l'escalier ; en mode escorté, c'est
  son porteur). La bannière d'objectif (table ET manette) affiche les deux.
  ⚠ **Deux vérifications DISTINCTES** (René, 2026-10-10) : les HÉROS n'ont qu'à être tous dans la salle
  de départ ; la personne à sauver doit, elle, être menée **SUR une case de l'escalier**
  (`captifLibereEtVivant()` — inchangé).
- **`battre_en_retraite` reste SANS AUCUNE condition** (René, 2026-08-21,
  inchangé) : décrocher doit rester possible au pire moment, loin de
  l'escalier.
- **Mission « secourir » = extraction, pas seulement libération**
  (§ ci-dessus) : `Quete::captifLibereEtVivant()` exige désormais que le
  captif libéré et vivant se tienne **sur l'escalier** (inchangé ; René a confirmé le 2026-10-10 de ne PAS l'assouplir en « salle de départ ») — généralise
  « escort » (Frozen Horror p. 19) à une vraie extraction plutôt qu'à la
  seule libération. `objectif_libelle` dit « … et le ramener vivant à
  l'escalier. ». **Mode escorté** (§ ci-dessus) : c'est la position DU
  PORTEUR qui compte, le captif n'en a plus.
- ⚠ **Repli écrit et testé pour les cartes déjà assemblées SANS cette
  couche** (campagnes EN COURS dans la vraie base) : `Carte::casesEscalier()`
  rend `[]`, et chaque lecteur (`MenuMoteur`, `ResolveurTour`,
  `Quete::captifLibereEtVivant()`) retombe alors sur le comportement d'avant
  (sortie possible n'importe où, mission accomplie dès la libération seule)
  — jamais une quête en cours rendue impossible à terminer.
- Rendu : silhouette DÉDIÉE, une teinte dorée discrète sur l'emprise 2×2 — pas
  un bloc plein comme le mobilier ou la glace, puisque l'escalier se
  traverse. `ESCALIER_ICONE` (`'stairs'`) dans `symboles.js`, lue par
  `DungeonGrid` (table ET manette, prop `stairs`), par `LegendeCarte` et par
  `ApercuSalle` (section dédiée quand il touche la salle du héros actif).

**Un allié traverse les héros et les autres alliés** (2026-10-01) — pas les
monstres, pas les meubles —, sans jamais s'arrêter sur une case occupée. Dans
un couloir d'une case, un héros posté entre lui et le monstre le laissait
**immobile** (`allie_immobile`) trois rounds de suite (test en jeu) : il
s'approche désormais aussi loin que la route le permet — ou, depuis le
2026-10-04, c'est le JOUEUR qui choisit vers quel adversaire approcher
(`se_deplacer_allie` ci-dessus) ; `allie_immobile` ne peut plus survenir
(aucun monstre atteignable → aucune destination proposée, jamais une option
que le résolveur refuserait).

`EtatGroupe` porte aussi **`journal_combat`** : les 24 dernières lignes de la
quête en cours, **rejouées depuis les événements** par le même formateur que la
diffusion temps réel. Le client ne s'en sert que si son fil local est VIDE
(chargement, reconnexion, joueur arrivé en retard) — le réappliquer à chaque
`.groupe.etat` écraserait les lignes reçues en direct par un instantané plus
ancien. Sans cela, un simple rafraîchissement du téléphone effaçait tout
l'historique des jets. Vide hors quête.

Tout `resultat` d'attaque porte les quatre clés de jet — `faces_attaque`,
`faces_defense`, **`face_touchante`**, **`face_defensive`** (valeurs de
`App\Engine\Des\FaceDeCombat`). Les deux dernières disent quelle face
RÉUSSIT pour chaque volée ; sans elles un client ne peut pas afficher un jet,
puisqu'un dé n'est un succès que relativement à qui le lance. La manette s'en
sert pour entourer les dés gagnants en vert (`JetDes.vue`), et les mêmes
valeurs repartent sous `des` dans `.combat.journal`.

La réponse `202` de `POST /groupes/{id}/choix` porte, à côté de `resultat`, une
clé **`des`** (2026-09-24) : le jet **unilatéral** de l'action (dés rouges de
résistance, jet de Mind, dés d'un piège), déjà mis en forme par
`JournalCombat::desJetUnilateral()` — exactement la forme `des` du fil, faces
gagnantes décidées. `null` quand l'action n'en a pas. Sans elle, la manette
restait muette sur la Boule de Feu que le joueur venait de lancer lui-même.

### Le fil de combat annonce TOUT effet automatique (2026-10-09, verdict Morcar §1-2)

Règle dure : **un effet automatique que rien n'annonce est injouable**. Le fil
(`.combat.journal` en direct, `journal_combat` au rejeu) est dérivé du résultat
de l'action par `JournalCombat` ; deux portes silencieuses le rendaient muet, et
toutes deux sont fermées.

- **Le registre `JournalCombat::TYPES`** liste chaque `type` d'action que le
  moteur peut rendre : `true` (une phrase existe dans `ligneType()`) ou une
  CHAÎNE (muet par choix écrit — la chaîne est la raison). Un type absent n'est
  plus le silence : le fil rend « Un effet automatique vient de se produire
  (type) » et le journal d'application consigne un avertissement.
  `AnnoncesEffetsAutomatiquesTest` parcourt les sources : tout `'type' => '…'` de
  `app/Partie` doit figurer au registre, tout type déclaré doit exister (les deux
  sens), et chaque type annoncé rend une vraie ligne.
- **Les listes d'actions du résultat** sont toutes parcourues
  (`JournalCombat::PHASES` : `tour_monstres`, `tour_allies`, `tour_sbires` ;
  `JournalCombat::LISTES_PLATES` : `ouverture_de_tour`, `coups_de_corne`,
  `filets_silencieux`, `meteores`, `annonces_automatiques`) et les actions IMBRIQUÉES aussi :
  `action` (l'embusqué joue tout de suite), `embuscades` et `apparitions` (d'un
  déplacement ou d'une action), `actions_composites`.
  `resultat.annonces_automatiques` est neuf : le tampon générique
  (`TamponAnnonces`) pour les effets qu'aucune action ne retourne (objet volé
  perdu de vue, détection de la Potion de vision).
- **Le rejeu relit `combat`, `action` ET `jet`** (`JournalCombat::TYPES_EVENEMENT`),
  fenêtre de 100 événements, 24 lignes rendues. Il ne relisait que `combat` : un
  sort de soin, un buff, un levier, une fouille, un déplacement de monstre ou un
  sort de contrôle du MJ sont journalisés `action`/`jet` et n'apparaissaient donc
  JAMAIS à un joueur qui rafraîchissait ou arrivait en retard. Un payload
  journalisé à part ET imbriqué dans celui de son parent n'est dit qu'une fois
  (dédoublonnage par contenu).
- **Ce qui s'ÉCOULE, s'ÉTEINT ou APPARAÎT sans qu'aucune action le retourne** (verdict
  Jungle 2026-10-10 §1). Le registre couvrait les TYPES d'action, pas les effets de
  DURÉE : le tic du poison, sa fin, la rupture de « Renforcé » au premier dégât, le
  sort qui revient, la nouvelle forme d'un boss, son apparition, la clôture d'un vote
  tombaient sans une ligne. Ils passent désormais par UNE porte,
  `TamponAnnonces::annoncer($groupe, $payload, $acteur)` : écrit au journal (type
  d'événement `action`, rejoué par `journal_combat`) ET rendu au fil en direct — rangé
  dans `resultat.annonces_automatiques` pendant une résolution (`resoudre()` ouvre la
  fenêtre), diffusé tout de suite (`.combat.journal`) sinon (ouverture de menu, vote,
  réaction). Chaque payload porte sa phrase DÉCIDÉE par le moteur (`texte`) ; le client
  ne la recompose pas. Types ajoutés au registre :
  - `condition_terminee` `{personnage_id, personnage, condition, origine, pourquoi, texte}`
    (ou `{monstre, instance_id, condition, pourquoi, texte}` pour un monstre) — fin d'un
    buff (`DureeEffet::libelleFin()` : « rompu : premier dégât subi », « dépensé par son
    attaque »…) ou d'une condition à durée entière (« prend fin : la durée est écoulée »).
    Point de passage : `MoteurSorts::retirerBuff()` / `decrementerDurees()` /
    `decrementerDureesMonstres()`.
    ⚠ **`plus_de_monstre_en_vue` tombe AU MOMENT où la vue du porteur se vide** (Courage :
    « The spell is broken the moment a monster is no longer in the hero's line of sight »,
    reference/16 §3bis ; potions de rage et de peau de givre : « as soon as »). Ce n'est
    plus au début du tour du porteur : `MoteurSorts::rompreBuffsDeVue()` est lu à la fin de
    chaque résolution (après l'action ET la phase des monstres, qui déplacent les figures)
    pour TOUS les héros, et au tour du porteur. Un buff de vue qui tombe emporte la seconde
    frappe qu'il armait (`attaque_supplementaire`), sauf celle d'une gorgée de Potion
    d'héroïsme bue ce tour.
  - `breuvage_dissipe` `{personnage_id, personnage, texte}` — une Potion d'héroïsme bue ce
    tour dont la seconde frappe n'a pas eu lieu : l'effet se dissipe à la FIN DU TOUR du
    héros (`MoteurPotions::dissiperBreuvageNonUtilise()`, appelé par `marquerCreneau()`), ou
    à l'ouverture du round si le tour s'est refermé sans « Terminer le tour » (filet de
    `ouvrirNouveauTour()`). Texte : « Albrecht : l'effet de « Potion d'héroïsme » se dissipe,
    faute d'attaque » (nom du catalogue, comme le menu). Une gorgée suivie de sa seconde
    frappe n'annonce rien.
  - `attaque_supplementaire_perdue` `{personnage_id, personnage, texte}` — un héros SE DÉPLACE alors que sa
    seconde frappe est en attente (décision de René, 2026-10-22) : la frappe tombe, et le fil le dit au geste.
    Texte : « Albrecht se déplace : son attaque supplémentaire est perdue. ». Point de passage UNIQUE :
    `ResolveurTour::resoudre()`, après la résolution réussie d'une option `mouvement` et avant `marquerCreneau()`
    (qui ne redit donc plus `breuvage_dissipe` pour la même gorgée). Le drapeau tombe, la marque `breuvage:{nom}`
    s'efface sans bruit (`MoteurPotions::oublierBreuvage()`), puis l'annonce passe par `TamponAnnonces`.
  - `saignement` `{personnage_id, personnage, cause, degats, pv_body_apres, tombe, reste, texte}`
    — poison, étreinte, rejetons, Chambre forte de glace, en fin de tour
    (« Tamsin : Empoisonné — −1 PV (5/8, encore 1 tour) »). `degats` = ce que le moteur a
    RETENU (réductions et réactions comprises).
  - `sort_regagne` `{personnage_id, personnage, sort, regain, texte}` — `RegainEffet::libelle()`
    (la Métamorphose revient quand le Body repasse au maximum).
  - `changement_phase` `{instance_id, nom, phase: {avant, apres, stats, sorts_termines?, flamme?, deplacement?}, texte?}` — l'annonce
    AUTONOME d'un changement de forme (écrite par `MoteurDegats`, pour les appelants qui ne
    relaient pas `changement_phase`) ; le rejeu l'écarte quand le coup qui l'a provoquée la
    porte déjà (`JournalCombat::signatureDeDoublon()`).
  - `reaction_monstre` `{instance_id, nom, mecanique}` — la défense à usage unique, avec le
    NOM de la créature.
  - `sans_effet` `"source" | "invulnerable" | null` (chantier 2026-10-23, *Return of the Witch Lord*) — un
    COUP qui n'entame rien : le jet se lit, `degats` vaut 0. `source` : l'arme employée n'est pas de
    celles qui blessent cette créature (Seigneur Sorcier : Lame des Esprits, Trait de Feu, Boule de Feu,
    Dague de jet magique) ; `invulnerable` : aucune arme ne la blesse (statues, non semées). Annoncé
    (« … cette arme ne le blesse pas », « … sans l'entamer »). Un sort refusé n'a pas de payload : il n'est
    pas OFFERT par le menu (`MoteurSorts::ciblesLegales()`).
  - `arme_brisee` `string | null` — le NOM de l'arme qu'un coup a brisée contre une créature invulnérable,
    sauf exemptée (Lame des Esprits). L'arme a quitté l'inventaire ; la ligne annonce « X se brise ! ».
  - `monstres_reveles` `{boss: [nom], monstres: [nom], texte}` — la salle qui se dévoile
    (« Gruulob apparaît, entouré de 2 Gobelins ! »).
  - `vote_resolu` `{vote, option_id, applique, decompte, texte}` — voir §Votes.
  Le `changement_phase` d'une action porte désormais **`stats`** :
  `{avant: {attaque, defense}, apres: {attaque, defense, pv_body, pv_body_max}}` (dés
  EFFECTIFS, effets de quête et sorts compris) ; la ligne devient « X vacille — et se
  relève sous une autre forme : Y ! (Attaque 3 → 4 dés, défense 4 → 5 dés, Body 3/3) ».
- **Potions bues** : `resultat.potion` porte `buveur` et `porteur` (noms) et, quand un buff
  est posé, `effets.buff_texte` (la liste `MotsClesEquipement::avantages()`). Le fil dit
  « Albrecht boit Fiole de soin : +4 PV de Body (dé 4) — Albrecht est à 6/8 PV »,
  « …Potion de défense : « Renforcé » : +2 dés de défense, Durée : prochaine défense »,
  « …Potion d'héroïsme : une seconde attaque ce tour ».
  ⚠ **La Potion d'héroïsme se boit AVANT la frappe** (2026-10-16, cartes 2021 et 2024 :
  « Drink this potion before you attack to make two weapon attacks instead of one »). Une
  gorgée ni offerte (`utiliser_objet` absente du menu) ni acceptée (422) une fois le héros
  AYANT AGI ce tour, ou quand une seconde frappe est déjà armée (drapeau
  `attaque_supplementaire` posé) : une seule gorgée par frappe. C'est `MoteurPotions::refusAvantAttaque()`,
  lu par `offrable()` (menu) et `boire()` (résolveur). Une gorgée déjà bue sous l'ancien ordre
  garde sa seconde frappe (le drapeau n'a pas changé de sens, seule la prochaine gorgée est gardée).
  ⚠ Le libellé de l'entrée le dit (`detail` : « Boire avant d'attaquer : une seconde frappe, ce
  tour seulement »). Une gorgée jamais suivie d'une frappe SE DISSIPE AU FIL (`breuvage_dissipe`,
  voir les annonces) au lieu de disparaître en silence à l'ouverture du round.
  Le drapeau est remis à zéro à chaque manche (`ouvrirNouveauTour()`) : une gorgée bue puis non
  suivie d'une frappe dans le même tour est perdue — limite nommée, non tranchée.
- **Fouille** : un monstre errant nomme le fouilleur (« Gobelin surgit du coffre que fouille
  Tamsin ! ») ; `carte_ecartee` (*Sixième sens*) se dit au fil : « Sixième sens : Tamsin remet
  la carte de piège sous le paquet et en tire une autre ». Seul un **piège** s'écarte (décision
  de René, 2026-10-10) : un monstre errant tiré reste tiré, sans dépenser la capacité.
  La règle a UN seul point de passage (`ResolveurTour::piocherAvecSixiemeSens()`), commun à la fouille de
  salle (`fouille_tresor`) et à celle d'un meuble (`fouille_mobilier`) : `carte_ecartee` se publie et se
  dit pareil dans les deux cas.
  Un `deplacement` qui porte `pieges_pressentis` (*Sens du piège*) se dit : « Tamsin pressent un piège caché tout près —
  (x, y) (Sens du piège ; il reste caché) » ; le piège reste `cache` sur la carte.
- **Un coup de monstre dit ce qu'il POSE et COMMENT il frappe** (partie du 2026-10-10).
  `attaque_monstre` (et chaque entrée de `frappe_de_zone.resultats[]`) publie
  **`conditions_posees`** : `[{nom, description}]`, la liste des conditions que CE coup vient
  de poser sur le héros (`nom` et `description` du catalogue `conditions`) — le venin
  (`Envenimé`, `venin: true`) et l'étreinte du Yéti (`Agrippé`, `etreinte_etablie: true`) à
  ce jour ; vide quand rien n'a été posé (coup manqué, venin résisté). Le fil la dit à la
  suite du coup, avant « s'effondre » : « Brokk est Envenimé — paralysé par le venin : il ne
  peut pas se déplacer, jusqu'à la fin du tour suivant ». ⚠ Toute condition qu'un coup de
  monstre pose s'ajoute à cette liste, à l'endroit où elle est posée
  (`MoteurDread::conditionPosee()`). **`portee`** (`"distance"` | `"corps_a_corps"`) est lue
  par le fil : à distance, « Gretzl tire sur Brokk (−2 PV) » / « …— et le manque » / « Brokk
  pare le tir de Gretzl » ; une `charge` n'est jamais un tir.
- **Le NOM d'un monstre, partout, est celui de l'ÉCRAN** (`InstanceMonstre::nomAffiche()` :
  habillage IA, ★ d'élite) — jamais `monstres.nom_base`. Valable pour toute étiquette d'un
  payload lu par le fil ou la table (`monstre`, `cible.nom`, `engendre.nom`, `invoques[].monstre`,
  `piege_explosion.cibles[].nom`, `changement_phase.avant`). Un test balaie les sources.
  Pour `changement_phase`, l'habillage vit sur l'INSTANCE : il survit au changement de
  forme. `avant` est donc le nom affiché, et `apres` le nom de la NOUVELLE FORME du
  catalogue quand l'instance est habillée (« Le Cœur-Liane Éveillé vacille — et se relève
  sous une autre forme : Demonspider ! »), sinon le nom affiché de la nouvelle forme.
- **Nouveaux payloads rendus** (tous dans `tour_monstres.actions` sauf mention) :
  `deplacement_monstre` (« avance de N cases »), `repli_tireur`, `monstre_reveille`
  (**retourné** désormais, devant l'action du réveillé, via `actions_composites` ;
  il n'était que journalisé), `monstre_enfume`, `monstre_enchaine`,
  `etreinte_maintenue`, `frappe_de_zone`, `charge`, `capacite_dread` (porte
  `monstre`), `spawn`, `rejeton_accroche`, `regeneration`, `vol_objet`,
  `objet_perdu` (via `annonces_automatiques`), `sbire_controle`
  (`tour_sbires`), `captif_libere`, `captif_repris`, `commandement_*`,
  `soin_allie`, `concentration`, `sacrifice_sort`, `s_ecarter_du_bloc`, `retraite`,
  `sortie`, `poussee`, `ouvrir_porte`, `oracle_salle`, `lacher_souris`, `detacher_rejetons`,
  `briser_glace`, `deplacement_allie`, `attente_allie`, `pieges_detectes` /
  `portes_secretes_revelees` (`methode: "clairvoyance"` seule : la fouille et
  l'Œil du mineur se disent déjà).
- **Passif jusqu'à déclencheur (Kellar's Keep, 2026-10-23)** : `monstre_s_eveille`
  (`{monstre, id, cause}`, `cause` ∈ `attaque` | `groupe_reuni` | `fouille`) — dans
  `tour_monstres.actions` quand l'éveil a lieu à la phase du MJ, dans
  `annonces_automatiques` quand il a lieu pendant l'action d'un héros (frapper, fouiller,
  via `TamponAnnonces`) ; `attaque_mind_monstre` (`{monstre, cible: {id, nom,
  personnage_id}, des: [face…], cranes, perdus, choc}`) dans `tour_monstres.actions`, après
  l'action de la figure. Une figure INTOUCHABLE (gargouille-statue, Bellthor avant son coup)
  n'est publiée par aucun champ : le menu ne lui offre aucune attaque, et `frapper()` la refuse.
- **Sorts de héros sans dégât** : le fil dit l'EFFET, plus « X lance Y » —
  soin (`+N PV de Body`, `releve`), soin de zone (`soignes[].releve`), Mind
  restauré, tour supplémentaire, mur posé, porte ouverte à distance, sort mental
  (voir ci-dessous) et soutien. Un soutien (Courage, Voile de Brume, Traverser la
  Pierre) publie `condition`, `source` et **`duree_texte`** (« jusqu'à sa
  prochaine attaque », « pendant 2 tours »), phrase décidée par
  `DureeEffet::libelle()` — un client ne la redérive pas.
- **En-tête des sorts de Dread** : chaque payload `sort_dread` / `sort_dread_annule`
  d'un tour de boss porte **`lanceur: {instance_id, nom}`** (posé une fois par
  `MoteurDread::signerLanceur()`). Le fil dit toujours une ligne
  « `<lanceur> — <sort>` » (+ « : N héros pris dans le sort » à partir de deux),
  puis une ligne par victime. En direct, l'acteur du fil est le HÉROS qui vient
  de jouer : il ne nomme plus jamais le sorcier, ce qui donnait « Maître des
  orages — » devant Foudroiement au rejeu et rien devant Tremblement de terre.

**Résultats contradictoires corrigés** :

- **Sommeil** (héros → monstre) : `effet_applique` dit si la condition est EN
  VIGUEUR après le lancer. Rompue sur-le-champ (`rupture_immediate: true`, un 6),
  il vaut **`false`** ; `condition` reste la condition VISÉE (même convention que
  les sorts de Dread, `resultats[].effet_applique: false` + `rupture_immediate.rompu`).
  Le fil dit « X subit Sommeil (Endormi)… puis s'en libère aussitôt · dés de rupture 2, 6 ».
- **« Résiste »** : `des.libelle_def` d'un jet de dés rouges dit ce qui s'est
  passé — « résiste » (rien ne passe), « résiste en partie » (des PV passent
  malgré des 5-6), « ne résiste pas » (tout passe). Un jet de Mind lit `issue`
  (`resiste` → « résiste », `subit_effet` → « ne résiste pas »).
- **Un seul jeu de dés** : `resultat.des_resistance` (la volée brute du moteur) et
  `des.def` sont **le même jet**, octet pour octet (test épinglé). `des.defensive`
  n'est PAS un jet : c'est l'ensemble des faces qui COMPTENT (`[5, 6]` pour le dé
  rouge, `FaceDeCombat` pour un jet de combat). La manette ne lit que `des`.
- **Fouille de zone** : `issue` ne dit plus « réussite » quand rien n'est trouvé —
  voir la décision du même jour plus bas (`reussite` = trouvé, `rien` = recherche
  réussie sans rien trouver, `echec` = jet raté ; `a_trouve` et `succes` inchangés).
  Le fil dit « bien cherché — aucun piège ni passage secret ici » (réussite sans trouvaille) ou « jet raté — rien n'est révélé (la zone peut encore cacher… ) » (échec) — deux phrases de sens opposé (2026-10-10). Dans `des`, `boucliers` d'un jet de Mind de compétence est désormais le COMPTE des faces gagnantes (crânes), plus un drapeau 0/1.
- **Levier** : un levier dont toutes les portes sont déjà ouvertes n'est plus
  proposé (`MoteurPortes::levierAOuvrir()`) ; le fil du forçage réussi sans porte
  dit « le passage est déjà ouvert ».

## Réactions hors tour

`POST /api/groupes/{identifiant}/reaction` — `{personnage_id, accepte}` →
`{reaction: {…}}`. **Membre uniquement**, et seulement pour **ses propres**
héros (422 sinon).

C'est la **seule action du jeu qui arrive en dehors du tour de son auteur**,
d'où sa route dédiée : elle ne peut passer ni par le menu (il n'y en a pas à ce
moment-là) ni par `/choix`, qui suppose que c'est votre tour. Deux cartes
officielles la réclament — *Dark Wings* (Warlock, « Reduce that damage to
zero ») et *Twisting Torrent* (Moine, « cancel that damage »), toutes deux
déclenchées **quand leur porteur encaisse**, donc pendant le tour d'un monstre.

**Neuf actions** de réaction existent aujourd'hui (`App\Engine\ReactionEffet`),
et la proposition porte laquelle dans `action` — le libellé du bouton en
dépend, « annuler les dégâts » étant faux pour la plupart d'entre elles :

| `action` | Carte | Ce qu'elle fait |
|---|---|---|
| `annule_degats` | *Dark Wings*, *Twisting Torrent* ; **talents achetés** *Roc* (Nain), *Évanescence* (Rogue), *Bouclier du serment* (Chevalier), une fois par quête, proposés au PORTEUR (`capacite` nomme le talent, sans `reaction: true`) | rend les PV du coup |
| `plancher_pv` | *Inébranlable* (Chevalier), *Cendres du Phénix* | les PV tombent à **1**, pas au-dessus — proposée **seulement** sur un coup mortel ; côté artefact, un dé de 5-6 détruit la pièce (`de_artefact`, `artefact_perdu`) |
| `annule_degats_voisin` | *Parade au bouclier* (Chevalier) | annule le coup d'un héros **au contact** : la proposition va au PROTECTEUR, les PV rendus à la victime (`victime_id`) |
| `riposte` | *Représailles* (Berserker) | **n'annule rien** : le Berserker encaisse et attaque aussitôt le monstre (`instance_id`), adjacence revérifiée à la résolution |
| `defi_errant` | *Défi du chevalier* | détourne sur soi le monstre errant qui vient de surgir : il se place au contact et frappe immédiatement |
| `soin_urgence` | — (potion / sort du héros) | le héros vient de **tomber** : il dépense une potion ou un sort de soin pour rester debout |
| `relance_attaque` | *Bouclier de l'Aube* (artefact, 2026-09-16) | rend les PV puis force le MONSTRE à relancer TOUTE sa volée d'attaque, défense rejouée — « en mieux comme en pire » (`des_attaque`/`des_defense` du `contexte` de la proposition) |
| `reflet_sort` | *Bâton Ancien* (artefact, 2026-09-16) | renvoie un sort de Dread (dégâts compris, et les sorts de CONTRÔLE sans dégât via `MoteurDread::sortDreadControle()`) au lanceur et à sa salle ; le porteur et ses compagnons y sont immunisés |
| `relance_benediction_oracle` | **Bénédiction de l'Oracle**, option (b) (First Light, FL-Q p. 6, lot C 2026-09-30) | rend les PV puis rejoue TOUT le jet de Défense avec des dés neufs — le nouveau résultat remplace l'ancien SANS CHOIX (« keeping the second result obligatorily », un gamble, pas une relance du meilleur) ; la Bénédiction se consomme qu'elle serve ou non. ⚠ SCOPÉ à la Défense — Attaque et Mouvement sont des dettes nommées, voir `docs/regles/artefacts.md` |
| `relance_jet` | **Vision du futur** (*Future Sight*, Wizards of Morcar, 2026-10-08) | relance TOUS les dés d'UN jet du héros — attaque, défense ou déplacement — juste après qu'il est tombé ; voir §Vision du futur |

⚠ `relance_attaque` et `reflet_sort` existaient déjà (2026-09-16) mais étaient
absentes de ce tableau — corrigé au passage du lot First Light C.

⚠ `defi_errant` a un **déclencheur à part** (`errant_revele`) : c'est la seule
réaction qui ne parte pas d'un coup encaissé, mais d'une carte de fouille qui
fait surgir un errant dans la salle. `degats` y vaut 0 — la manette doit donc
lire `action` avant d'écrire « tu viens d'encaisser… ».

⚠ **Le défi ne décide pas seul de la frappe du surgissement** (2026-10-16, carte
2024 *Wandering Monster* : « The monster immediately attacks »). Tant que la
proposition est ouverte, le monstre **n'a pas frappé** et ne joue pas au tour des
monstres (`MoteurReactions::instancesEnAttenteDeDefi()`). La réponse tranche :
- **accepté** → le monstre se place au contact du Chevalier et le frappe (`frappe`,
  comme aujourd'hui) ; rien n'est dû au fouilleur ;
- **refusé**, **expiré** (rattrapé à la lecture d'état) ou **impossible à placer** → le
  monstre frappe le **fouilleur**, si celui-ci est toujours à son contact : la
  réponse porte `active: false` et `frappe` (l'`attaque_monstre` avec
  `apres_defi`). Sans frappe due (le monstre n'était pas au contact au surgissement, ou
  le fouilleur s'en est éloigné), la réponse n'a pas de `frappe` : le monstre jouera au
  tour des monstres, comme tout errant.

⚠ **`soin_urgence` est la seule qui ne DÉFAIT rien : elle paie.** Elle n'est
proposée que si le héros tombe **à 0 PV** et qu'il lui reste un remède, et elle
arrive **après** toutes les autres — une capacité comme *Inébranlable* ne coûte
aucun objet, autant qu'elle passe d'abord. Deux conséquences :

- la proposition porte **`soins: [{cle, type, nom, soin}]`** — `cle` vaut
  `potion:{inventaire_id}` ou `sort:{sort_id}`, potions d'abord. La manette
  affiche **un bouton par remède** (le choix compte : une potion se consomme
  pour de bon, un sort revient à la quête suivante), et la réponse porte
  `soin` : `POST /reaction {personnage_id, accepte, soin?}`. ⚠ `soins` **est la
  liste blanche** — une clé absente retombe sur la première entrée proposée,
  jamais sur l'inventaire d'un compagnon ;
- elle vaut **quelle que soit la cause de la chute**, y compris `piege` et
  `rejeton`, hors de `SOURCES_REACTIVES`. Cette liste répond à « quel coup
  peut-on annuler ? » ; se soigner n'annule rien, et refuser la potion à un
  héros tombé dans une fosse n'aurait aucun sens à la table.

**Ordre des opérations, et il est délibéré.** La phase des monstres se résout
dans la requête HTTP d'un *autre* joueur, à l'intérieur d'une transaction :
rien ne peut l'y suspendre le temps d'un aller-retour vers un téléphone. Le
coup est donc **appliqué**, puis la question posée — l'ordre même de la table,
où l'on annonce les dégâts avant que le joueur dise « j'annule ». Accepter
**défait** le coup.

1. `MoteurDegats` applique les dégâts, puis `MoteurReactions::proposer()` dépose
   `etat_personnage_quete.reaction_en_attente` si le héros a un sort réactif
   **disponible**.
2. `.reaction.proposee` part sur le canal **privé** `joueur.{id}` :
   `{groupe, reaction: {personnage_id, sort, description, source, degats,
   expire_dans}}`. C'est sa décision — ni la table ni les autres manettes ne la
   reçoivent.
3. La proposition est **aussi** exposée dans `EtatGroupe.entites[]` du héros
   sous `reaction_en_attente` : une manette rechargée entre-temps perdrait
   sinon la proposition, et avec elle le pouvoir du joueur, sans qu'aucun écran
   ne le dise.
4. Le joueur répond. `accepte: true` → PV rendus, héros **relevé** s'il était
   tombé de ce coup, sort passé à `disponible = false`, entrée `combat` au
   journal, `.groupe.etat` rediffusé. `accepte: false` → rien, le sort est
   conservé. Dans les **deux** cas la proposition est consommée.

La ressource dépensée dépend de la source : un **sort** (`disponible = false`),
une **capacité de carte** « once per quest » (`capacites_utilisees`), ou un
**Style Élémentaire** du Moine (`styles_epuises`, cf. §Capacités de carte). Une
réaction dont la cible a disparu entre-temps — le monstre abattu, éloigné — ne
dépense rien et répond `active: false` avec une `raison`.

Sources réactives : `attaque_monstre` · `sort_dread` · `tir_ami`. ⚠ **Pas**
`rejeton` : les cartes parlent d'un coup encaissé, alors que les jetons de
rejeton sont une hémorragie automatique en fin de son propre tour — les faire
annuler viderait la mécanique du jeton. Fenêtre de décision : **45 s**
(`ReactionEffet::FENETRE_SECONDES`) ; passée, la réponse `true` est refusée en
422 et la manette répond `false` d'elle-même plutôt que d'afficher une feuille
morte.

**Le TPK attend la réponse** (2026-08-13). Un coup qui achève le **dernier**
héros debout concluait le round en `echouee` avant que le téléphone ait sonné :
la potion arrivait sur une quête déjà perdue. Le verdict de fin de round est
désormais **suspendu** tant qu'une proposition capable de relever quelqu'un
attend — `annule_degats`, `plancher_pv`, `annule_degats_voisin`, `soin_urgence`,
`relance_attaque`, `reflet_sort`, `relance_benediction_oracle`, `relance_jet` (ni `riposte` ni
`defi_errant` : ils frappent, ils ne relèvent personne). La
quête reste `en_cours`, tout le monde à terre, et c'est la **réponse** qui
tranche : accepter la relève, refuser prononce le TPK.

⚠ Un round suspendu ne prend **aucun snapshot** `nouveau_tour` : un instantané
« tout le monde au sol » deviendrait faux dès la potion bue, et c'est lui que
`/reprise` rechargerait.

⚠ Si personne ne répond — téléphone verrouillé, appli fermée — l'expiration
côté serveur **n'atteint aucun client**. Le rattrapage
(`MoteurReactions::rattraperExpiration()`) purge les propositions périmées et
reprend le verdict ; il est appelé au **battement de cœur de la table**
(`POST /table/ping`, le seul ticker fiable) et à chaque **`GET /etat`** pour une
partie jouée sans écran de table. Sans lui, un groupe entièrement à terre
resterait en quête pour toujours.

### Vision du futur (*Future Sight*, 2026-10-08) — `action: relance_jet`

« This spell may be cast at any time and does not take an action. You may re-roll
all dice for any one attack, defense or movement roll. Discard after use. »
**Décision de René : la relance est proposée JUSTE APRÈS le jet** — le résultat
est montré au héros qui connaît le sort (non encore dépensé cette quête), le
serveur attend sa réponse **avant de l'appliquer**, et s'il relance, TOUS les dés
de ce jet sont relancés et le nouveau résultat s'applique. Le sort est défaussé
quand il sert, jamais quand on le refuse. Neuvième action de réaction ; son champ
**`jet`** dit lequel des trois.

**Deux sources, une seule offre** (2026-10-08, `MoteurReactions::sourceVisionDuFutur()`) :
le héros reçoit la relance s'il **connaît** le sort (grimoire, non épuisé et non oublié
pour la quête), ou s'il **porte** son parchemin `Parchemin : Vision du futur` au sac. Le
grimoire passe d'abord — le sort se défausse par son `disponible`, le parchemin se
**retire du sac** quand il sert. Une relance dont le parchemin a disparu entre l'offre et
la réponse est refusée : l'action reprend avec son jet d'origine, jamais une relance
gratuite.

| `jet` | Quand | Ce qui est suspendu | Ce que la relance remplace |
|---|---|---|---|
| `attaque` | le héros frappe (`POST /choix`) | **l'action entière** : `resultat.type = "jet_en_attente"`, rien n'est écrit (ni dégâts, ni mort, ni butin, ni créneau) | les dés d'attaque du héros — la défense du monstre, déjà tombée, est gardée |
| `deplacement` | le d6 du tour tombe, à l'ouverture du tour du héros | le héros ne peut RIEN jouer (`/choix` → 422) ; les effets du jet (usure des Bottes, rupture d'Évanescence) ne s'appliquent qu'à la réponse | tous les dés de déplacement du tour |
| `defense` | un monstre blesse le héros, pendant la phase des monstres | **rien** — voir ci-dessous | les dés de défense du héros — l'attaque du monstre, déjà tombée, est gardée |

⚠ **Pourquoi la défense n'est pas suspendue** : la phase des monstres se résout
dans la requête d'un *autre* joueur, à l'intérieur d'une transaction (voir
« Ordre des opérations »). Le coup est donc appliqué puis défait si on relance — la
même couture que la Bénédiction de l'Oracle. L'attaque et le déplacement, eux, se
jouent dans la requête de leur auteur : l'attaque s'**interrompt** au milieu de son
jet (`ResolveurTour::frapper()` → `JetEnAttente`), la transaction est annulée, et la
réponse **rejoue** l'action avec la volée que le joueur a vue (refus) ou des dés
neufs pour son seul camp (acceptation).

**La proposition** (`.reaction.proposee` sur `joueur.{id}`, et
`EtatGroupe.entites[].reaction_en_attente`) porte, en plus des champs communs :

- `jet` ∈ `attaque | defense | deplacement`, `sort` (« Vision du futur » ; « parchemin de Vision du futur » quand la relance vient du sac) ;
- `parchemin` : `true` si la relance vient du sac (le parchemin sera retiré à l'acceptation), `false` si elle vient du grimoire ;
- `des` : les dés **que le héros peut relancer** (faces de `FaceDeCombat`, ou des
  entiers pour le déplacement) ; `des_adverses` : la volée d'en face, qui ne sera
  **pas** relancée ; `touchante` / `defensive` : la face qui compte pour chacune
  (décidées par le moteur, jamais redéduites) ;
- `resume` : la phrase du résultat, **décidée par le serveur** (« Tu touches 3 fois,
  Gobelin pare 1 : 2 points de dégâts. »).

⚠ `EtatGroupe` ne publie **jamais** `reprise` (l'action à rejouer : option du menu,
paramètres, jets tombés) — ce n'est pas une information de jeu — ni `inventaire_id`
(la ligne du sac d'un parchemin de relance : identifiant interne, relu par le serveur
seul à l'acceptation).

**La suspension d'une attaque.** `POST /choix` répond `202` avec
`resultat: {type: "jet_en_attente", jet: "attaque", sort, faces_attaque,
faces_defense, face_touchante, face_defensive, resume, expire_dans}` et **`des: null`**.
Le menu reste en cache (la reprise le consomme) ; aucune narration, aucun menu
suivant, aucune ligne de combat : l'action n'a pas eu lieu. Tant que l'offre attend,
toute autre action du héros est refusée en 422.

**La réponse** — `POST /reaction {personnage_id, accepte}`, comme toute réaction —
rend `{reaction: {type: "reaction", action: "relance_jet", jet, active, sort, …}}` :

- `attaque` : `reaction.resultat` et `reaction.des` sont ceux qu'aurait rendus
  `/choix` (la manette les révèle comme après n'importe quel choix) ;
- `deplacement` : `reaction.des_deplacement`, `reaction.total` (le jet retenu) ; un
  nouveau menu part avec la portée décidée par ce jet ;
- `defense` : `degats_annules`, `degats_relance`, `pv_body_apres`, `faces_attaque`,
  `faces_defense`, `texte`.

**Refus par défaut, jamais un groupe figé.** Fenêtre `FENETRE_SECONDES` (45 s).
Une réponse **tardive** vaut un refus (et non un 422, contrairement aux autres
réactions : jeter l'action suspendue la perdrait). Si personne ne répond,
`rattraperExpiration()` **reprend** l'action avec le jet d'origine — mêmes appelants
que ci-dessus (battement de cœur de la table, `GET /etat`).

`relance_jet` compte parmi les actions qui suspendent le TPK (la défense relancée
peut relever un héros). Hors périmètre, nommé : les jets de défense contre un sort
de Dread, un piège ou un tir ami (ils n'ont pas la volée d'un monstre à rejouer), la
flèche de Vindication et la Dague de jet magique (aucun jet d'attaque), et les
attaques d'un allié ou d'un mercenaire.

## Votes de groupe (doc 05 §5)

Un seul vote actif par groupe (cache + journal). Types MVP : `retrait_joueur`
(en quête ; le joueur visé ne vote pas ; majorité requise, **égalité = il
reste**) et `choix_groupe` (question + options posées par le MJ ou un joueur ;
résolution à complétude des votants, majorité simple — **égalité = la première
option au décompte stable** (ordre de déclaration), choix déterministe MVP à
raffiner en playtest).

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| POST | /groupes/{identifiant}/votes | {type, question?, options?: [{id, libelle}], cible_joueur_id?} | lance le vote (422 si un vote est actif) |
| POST | /groupes/{identifiant}/votes/bulletin | {option_id} | vote du joueur ; à complétude → résolution |
| GET | /groupes/{identifiant}/votes | — | vote actif ou null |

Résolution `retrait_joueur` : option `oui` majoritaire → le joueur quitte le
groupe avec **sa part de l'or d'avant la quête** (`quetes.or_initial` ÷ membres,
doc 05 §5) versée à son personnage ; personnages détachés (groupe_actif_id null).
Hors quête, pas de vote : `POST /groupes/{identifiant}/depart` (part du pot
commun ÷ membres présents).

Broadcasts canal `groupe.{identifiant}` : `.vote.lance` ({vote}), `.vote.maj`
({decompte, exprimes, attendus}), `.vote.resultat` ({option_id, applique, **texte**}) puis
`.groupe.etat` si l'état a changé.

**Résolution d'un vote — une LIGNE, et elle survit au retour au hub** (verdict Jungle
2026-10-10 §1). `resultat.texte` est la phrase décidée par `VoteGroupe::annoncerResolution()`
(« Vote de retraite (0 recommencer, 0 arreter, 3 continuer) : on continue — rien ne change, la
quête se poursuit » ; « Vote de sortie (3 oui, 0 non) : le groupe quitte le donjon et rentre au
hub »). Elle est journalisée (`action`, payload `vote_resolu`) et diffusée au fil
(`.combat.journal`) AVANT d'agir — un « continuer » ne change rien sur le plateau, c'est
pourquoi il faut le dire. Pour le vote de SORTIE appliqué, le fil de la quête n'est plus lu une
fois au hub : l'état du hub porte `groupe.vote_sortie` = `{quete_id, texte, decompte, applique}`
(`null` sinon), borné à la dernière quête achevée comme les autres annonces de fin de quête,
rendu par `AnnonceHub`.

## Pièges (doc 10 — tout passe par les menus, pas de nouvel endpoint)

### Les trois pièges de sol, enfin tels que le livret les décrit (2026-09-24)

⚠ **Constat qui a motivé cette section** (René : « je semble toujours avoir des
trous ») : `AssembleurCarte::placerPieges()` posait **le premier piège du
catalogue pour CHAQUE piège** — `Piege::orderBy('id')->value('id')`, soit la
Fosse. Mesuré sur toutes les cartes en base : 6 pièges, 6 fosses. La Chute de
blocs et le Piège à lances n'étaient **jamais** placés. Et même posée, la Chute
de blocs n'aurait rien bloqué : `bloque_passage` n'avait **aucun lecteur**.

**Tirage** : chaque piège posé tire son type parmi les pièges **de sol** du
catalogue (jamais un piège de coffre/meuble, dont le déclencheur est
`ouverture_tresor`), par le PRNG déterministe de l'assemblage.

**Valeurs sourcées** — livret de Zargon **p. 14** (photo de René, 2026-09-24,
« Pit / Spear / Falling Block Traps »), recoupé par `reference/16_armurerie.md`
§716 et `reference/17_mobilier.md` §121. Le catalogue les avait aplaties à
« 1 PV » :

| Piège | Déclenchement | Après |
|---|---|---|
| Fosse | 1 PV de Body | la tuile reste ; **le tour du héros se termine** |
| Piège à lances | **1 dé de combat** : un crâne = 1 PV de Body | pas de tuile (*« there are no spear trap tiles »*) → **détruit** ; **le tour se termine** |
| Chute de blocs | **3 dés de combat**, 1 PV par crâne, **aucune défense** | la case devient un **BLOC PERMANENT** ; le héros avance ou recule ; **le tour se termine** |

⚠ **« Their turn immediately ends »** figure sous les TROIS pièges : le héros
qui déclenche un piège ne garde **ni son déplacement restant ni son action**.

Le payload d'un déclenchement (`declenchement`, `pieges_declenches[]`) porte les
faces du jet quand il y en a un : `faces: [str]` (faces de dé de combat) et
`touches` (crânes comptés). ⚠ C'est ce qui permet au fil et à la scène de table
de DESSINER les dés du piège, comme ceux d'une attaque.

**Les pièges croisés en chemin se DISENT tous, par leur type** (partie du 2026-10-10).
Un `deplacement` porte `pieges_declenches[]` (ce qui a blessé, retenu, téléporté…),
`pieges_esquives[]` (les lianes esquivées sur un bouclier : le héros CONTINUE, le jet a
eu lieu et le piège est devenu connu de tous) et `pieges_reveles[]`/`pieges_pressentis[]`
(détection). Le fil rend `pieges_esquives` PUIS `pieges_declenches`, chaque entrée par
sa phrase de type (`piege_esquive`, `piege_teleporte`, `piege_ignore`…, jamais toutes par
celle de la fosse) — « Piège de lianes jaillit — Tamsin esquive les lianes et poursuit sa
route ». La scène de table (`.table.scene`, genre `piege`) lit les MÊMES clés dans le même ordre
(`JournalCombat::piegesCroises()`) : l'esquive y a sa scène (« Piège de lianes esquivé »). Même règle pour un déplacement FORCÉ : `sort_dread.repousse.declenchements[]`
(Ouragan) et `possession_deplacement.pieges_declenches[]` (nouveau) portent aussi les
fosses ignorées et les lianes esquivées croisées sur la route.

**Le bloc tombé** (René, 2026-09-24) :
- il bloque le **passage** (sourcé : « *the trap space is now a permanent block
  in the game* ») **et la VUE**, comme un mur — lu par la boucle unique de
  `FabriqueGrille::pour()`, jamais par une seconde ;
- il est publié dans `EtatGroupe.carte` pour que la table et la manette le
  dessinent comme un bloc de pierre, **pas** comme un trou ;
- ⚠ **Le héros sur la case CHOISIT : avancer ou reculer** (René ; livret p. 14 :
  *« the hero then decides to move ahead or move back to an empty square »*).
  **Au plus deux cases** : **reculer** = la case d'où il venait (libre par
  construction, donc la liste n'est jamais vide) ; **avancer** = la case suivante
  dans le sens de sa marche, si elle est vide et praticable. Tant qu'il n'a pas
  choisi, son menu ne contient QUE l'option `s_ecarter_du_bloc`, qui porte
  `parametres.cases: [{x, y, sens: "avancer"|"reculer"}]` — la **liste blanche**
  que le résolveur revalide. Corps : `{option_id: "s_ecarter_du_bloc",
  parametres: {x, y}}`. L'état « doit s'écarter » vit en **colonne** (jamais en
  cache : un téléphone rechargé doit retrouver le choix en attente). Une fois le
  choix fait, **son tour se termine** (livret) — le livret ajoute que choisir
  d'avancer peut l'isoler à jamais du groupe : la manette l'annonce.
  **Mis à terre par le bloc** (2026-11-07) : le choix reste posé avec
  `apres_chute: true` ; relevé par n'importe quel chemin, son prochain menu ne
  contient que `s_ecarter_du_bloc` (`parametres.apres_chute: true`, `creneau:
  interaction` — gratuit, il a déjà perdu son tour), vers les cases encore libres
  (toute case libre au contact du bloc à défaut). Avant, il restait debout dans la
  pierre (partie réelle).
- **Le bloc tombé porte sa tuile** (2026-11-07) : `pieges[].symbole_url` est publié
  pour l'état `bloc` (« use the falling block trap tile », First Light p. 10).

Cycle : **caché** (placé à l'assemblage) → **détecté** (action Fouiller réussie
sur la zone ; auto pour un héros adjacent possédant le nœud *Œil du mineur*) →
**désamorcé** / **franchi** / **déclenché** — ou, pour la Fosse, **fosse
ouverte** (`fosse_ouverte`), et pour la Chute de blocs, **bloc** (`bloc`). L'état des pièges vit dans la carte
de la quête.

- **Déclenchement** : un héros qui entre sur la case d'un piège **caché OU
  détecté** (déplacement traversant inclus) le déclenche : effet du tableau ci-dessus, puis **fin du tour** du héros (livret p. 14) ;
  `piege_a_lances`/`chute_de_blocs` à usage unique. Journal + narration.
  ⚠ **Détecté compris depuis le 2026-09-27** (René : « il est plutôt facile de
  contourner les trappes ») : un piège connu se foulait sans rien subir, ce qui
  vidait le saut et le désamorçage. Le **trajet** (`deplacement/apercu` et la
  résolution, même point de passage `ResolveurTour::cheminDuHeros()`) évite les
  pièges détectés quand un détour est **payable** ; sinon il les traverse, et
  l'aperçu les liste dans `pieges`. Viser la case d'un piège, c'est choisir d'y
  marcher. Aucun champ ne change.
- **Désamorcer** (option de menu si adjacent à un piège détecté) : jet de Body
  difficulté 1, réservé au Nain OU à un porteur de la Trousse à outils ; échec
  → le piège se déclenche sur le désamorceur (choix MVP, question ouverte n°3).
- **Franchir un piège détecté franchissable** (`franchir_{x}_{y}`, option de
  menu si adjacent) : la **Fosse**, et depuis le 2026-09-27 la **Chute de
  blocs** tant qu'elle n'est pas tombée (livret p. 14, « sautée avant
  déclenchement ») — jamais le Piège à lances. Jet de Body difficulté 2
  (départ playtest) ; échec = le héros atterrit sur le piège et le déclenche.
  Sur une Chute de blocs ratée il se retrouve **sur le bloc** : `piege_a_ecarter`
  est posé et le menu ne contient plus que `s_ecarter_du_bloc`, comme après un
  déclenchement en marchant.
  **On choisit où atterrir** (René, 2026-11-07 : « il faudrait tout le temps
  choisir la destination quand on saute ») : chaque option de saut porte
  `parametres.arrivees: [{cle: "x,y", nom, x, y, sens: "droit"|"diagonale"}]` —
  tout droit et les deux diagonales de l'autre côté, seulement là où l'on peut
  s'arrêter (`MoteurPieges::arriveesDeSaut()`) ; aucune arrivée, aucun saut offert.
  La manette ouvre « Où atterrir ? » ; corps `{option_id, parametres: {cle}}`. Sans
  `cle` : tout droit s'il est permis, sinon la seule arrivée, sinon 422.
- **Descendre dans une fosse ouverte** (`descendre_fosse_{x}_{y}`, type
  `descente_fosse`, créneau `mouvement`, 2026-11-07) : First Light p. 9, « you must
  voluntarily fall into the pit (suffering damage) and do combat with the monster
  from in the pit ». Le héros entre dans la fosse (son mouvement du tour), la chute
  fait ses dégâts par le déclenchement ordinaire (résultat `descente_fosse` avec
  `declenchement`), et **son action reste**. Fosse ordinaire au contact (la fosse
  longue a sa propre mécanique) — **même occupée** : une fosse se partage (« except
  when you are […] in a pit trap », First Light p. 7), comme un saut raté y pose
  déjà le héros.
- **Couloirs** : une ou deux voies (LR p. 11), tirées **une sur deux** par
  couloir (`AssembleurCarte::CHANCE_VOIE_UNIQUE`). Un couloir à voie unique ne
  reçoit **jamais** de Chute de blocs : tombée, elle fermerait le passage à
  jamais.
- **`mare_acide`** (The Crypt of Perpetual Darkness, G1798 p. 5, chantier EXT-CRYPTE 2026-10-23) : la Mare d'acide
  déclenchée reste au sol, armée, connue et sautable — elle se déclenche à CHAQUE pas (`MoteurPieges::ETAT_MARE`), et
  n'est PAS une fosse : son libellé et sa légende ne disent pas « y marcher fait tomber », elle ne reçoit ni
  l'immobilisation (`immobilise: false`) ni les protections contre les fosses. Publiée sous son propre état.
- **EtatGroupe.carte** gagne `pieges: [{x, y, etat: "detecte|fosse_ouverte|mare_acide|desarme|declenche|bloc",
  nom, zone?: [{x, y}]}]` — les pièges **cachés n'y figurent jamais** (la table ne les montre
  pas). EtatGroupe.entites héros gagne `niveau`. `zone` (Lame balançoire
  seulement, voir plus bas) n'est publié que sous les **mêmes règles de
  brouillard et de fouille** que `x`/`y` — une zone non détectée reste absente.
- **`fosse_ouverte`** (René, 2026-09-27 : « avoir un état différent sur la
  carte pour identifier un piège détecté sans être déclenché ») : une Fosse
  DÉCLENCHÉE ne repasse plus à `detecte`. Le trou reste (livret p. 14) mais il
  ne se lit plus comme un piège intact : `detecte` veut désormais dire
  **détecté et jamais déclenché**, sans exception. Une fosse ouverte reste
  **armée** (y marcher la déclenche à nouveau) et **se saute**, mais **ne se
  désamorce pas** (« non applicable une fois déclenchée — le trou reste »,
  doc 16 §7.3) : le menu n'offre plus `desamorcer_{x}_{y}` sur elle. Les
  quêtes déjà en cours gardent leurs fosses ouvertes sous `detecte` : rien ne
  permet de les distinguer après coup.

### Against the Ogre Horde — la Lame balançoire et la Fosse des ténèbres (livret F9528 p. 4-5, lot B, 2026-10-02)

Deux pièges `boite: "horde_ogre"` — posés sur la carte **seulement** si le
thème de bestiaire du groupe inclut cette boîte, même lecture que
`Terrain::boite` (§Symboles de la carte et légende).

**Lame balançoire** (*Swinging Blade Trap*, p. 4-5) : le PREMIER piège du jeu
à occuper **plusieurs cases**. Une case de déclenchement (« gold overlay »)
et une **zone** de 3 cases (la case de déclenchement incluse), ligne
horizontale ou verticale selon ce que la salle offre au tirage — forme non
sourcée par le livret (porté sur un plan imprimé que les donjons générés ne
reprennent pas), décision de jeu documentée dans `AssembleurCarte::placerLameBalanciere()`.
Jamais posée en couloir, jamais sous le plancher de cases jouables
(`CASES_JOUABLES_MINIMUM`, §2.12 ter). Au plus une par carte.
- Détection : identique aux autres pièges de sol, « Fouiller la zone » sur la
  salle qui contient la case de déclenchement (la zone y est forcément
  entière, par construction).
- Déclenchement (marcher sur la case dorée, OU échec de désamorçage) : **2
  dés d'attaque** de Zargon contre **chaque héros présent sur une case de la
  zone**, qui se défend normalement (`desDefenseHerosDetail`) — à la
  différence du Piège à lances/Chute de blocs, qui ne lancent **jamais** de
  défense. Payload : `{type: "piege_declenche", zone: true, piege, personnage
  (le déclencheur), cibles: [{personnage, des_attaque, des_defense,
  faces_attaque, faces_defense, degats, pv_body_apres, tombe}, ...]}`. ⚠ Reste
  **armée** après (rien ne limite son usage dans le texte) : aucun changement
  d'état n'est écrit, contrairement à la Fosse ou au Piège à lances.
- Désamorçage — procédure **dédiée**, jamais le jet de Body ordinaire : le
  **Nain réussit automatiquement**, sans aucun dé (`{methode:
  "nain_automatique", succes: true}`) ; tout autre héros habilité (Nain,
  Explorateur, Trousse à outils, nœud *Désamorçage*) lance **UN SEUL dé de
  combat** — bouclier (blanc ou noir) = désarmée, crâne = **la zone entière se
  déclenche aussitôt** (`{methode: "trousse_de_combat", face, declenchement}`,
  sans exception du nœud « Désamorçage » qui adoucit l'échec sur les autres
  pièges — le texte ne connaît ici aucune exception).
- `EtatGroupe.carte.pieges[]` gagne `zone: [{x, y}]` sur cette seule entrée,
  publiée **seulement** une fois le piège lui-même connu (même garde que les
  autres pièges — un piège caché ne publie jamais sa zone non plus).

**Fosse des ténèbres** (*Pit of Darkness*, p. 5) : variante de la Fosse — même
cycle, même `franchissable` (jet de Body pour sauter une fois détectée), mais
:
- **jamais désamorçable** (`desarmable: "non"` — colonne existante, désormais
  lue par `MenuMoteur::generer()` : l'option `desamorcer_{x}_{y}` n'apparaît
  **jamais** sur elle) ;
- dégâts de chute **selon l'armure portée au moment de la chute**, et non
  plus 1 PV fixe : 1 PV (aucune armure, ou non métallique), 2 PV (armure
  métallique), 3 PV (Armure de plates). Le payload `piege_declenche` est
  inchangé dans sa forme (`degats`), seule la **valeur** varie.

## Mobilier (doc 17 — catalogue de référence, aucun nouvel endpoint)

Table, coffre, trône, établi d'alchimiste, tombeau, bibliothèque, râtelier
d'armes, armoire (8 types de `mobiliers`, emprise 1×1 ou 1×2 mesurée sur les
cartes de quête officielles) posés dans les salles (jamais en salle de départ,
jamais en couloir) par `AssembleurCarte::placerMobilier()`, densité 0 à 3 par
salle.

Chaque meuble porte **deux drapeaux INDÉPENDANTS** (`mobiliers.bloque_mouvement`,
`mobiliers.bloque_vue` — portage, aucun livret ne traite la question) : une
table bloque le passage mais on voit par-dessus, une bibliothèque bloque les
deux. Les deux sont lus par **`FabriqueGrille::pour()`, source unique de
cette occupation ET de cette opacité**, partagée par le déplacement, le
ciblage et la ligne de vue :
- `bloque_mouvement` → `Grille::obstruer()` → infranchissable
  (`estTraversable()`), tous les 8 types aujourd'hui.
- `bloque_vue` → `Grille::occulter()` → coupe `ligneDeVue()`
  **inconditionnellement, comme un mur** — indépendant de `figuresBloquent`
  (qui ne concerne que les FIGURES interposées : héros, monstres, alliés).
  Vrai pour Bibliothèque, Râtelier d'armes, Armoire (mobilier haut) ; faux
  pour Table, Coffre, Trône, Établi d'alchimiste, Tombeau (mobilier bas).

Historique : un meuble `bloquant` unique occupait la même case qu'une figure,
ce qui coupait aussi la ligne de vue dès qu'un appelant passait
`figuresBloquent: true` (le cas de toute arme à distance, `MenuMoteur`) — une
table arrêtait donc les flèches. Corrigé en séparant les deux propriétés.

Invariant garanti à l'assemblage : aucun meuble ne peut isoler une case par
ailleurs atteignable (placement abandonné plutôt que posé si la connexité de
la salle romprait) — verrouillé par `tests/Feature/Partie/CouloirsTest.php`.

⚠ **Une salle PEUT désormais n'avoir qu'un seul accès, secret** (René, 2026-08-24) :
`AssembleurCarte` rend une arête de l'arbre couvrant `secrete` — **au plus une**, une
feuille, jamais celle qui sort de la salle de départ, et **un donjon sur deux**
pour que la découverte reste une surprise plutôt qu'une routine. ⚠ Le taux est
tenu par un **compteur de pitié** sur le groupe (`groupes.chance_passage_secret`) :
50 % de base, **+10 points** par carte sèche, retour à 50 dès qu'un passage tombe —
un tirage pur peut sécher toute une campagne, et cette série-là ne se lit pas comme
du hasard. Jamais plus de cinq cartes sèches d'affilée. L'invariant « jamais tributaire
d'une porte secrète » est retiré : sa justification (« un jet raté figerait le groupe »)
est périmée depuis que « Fouiller la zone » est offerte à chaque tour sans limite et que
`battre_en_retraite` n'a aucune condition. Conséquence assumée, salle-objectif comprise :
une quête peut se perdre faute d'avoir cherché.

### Wizards of Morcar — pièges magiques, coffres, potions et artefacts (lot 1b, 2026-10-06)

Trois pièges `boite: "wizards_of_morcar"`, tous `detectable: false` — **ne se
révèlent JAMAIS** (fouille, Œil du mineur, Potion de Vision, Sens du piège)
et n'apparaissent donc **jamais** dans `EtatGroupe.carte.pieges`, même sous
l'état `cache` : la carte ne publie que ce qui a été trouvé ou déclenché, et
ces trois-là ne sont trouvés que par accident (y marcher).

- **Piège de téléportation** (*Teleport Trap*) : paire A/B posée à
  l'assemblage. Marcher sur A téléporte sur B (si libre et dans une salle
  découverte, sinon rien ne se passe et le piège reste armé), **désoriente**
  (le tour se termine — héritée du mécanisme générique « un piège de sol
  vient de se déclencher »). Payload : `{type: "piege_teleporte", piege,
  personnage, destination: {x, y}}` (ou `{..., teleportation_echouee:
  true}` si la destination est refusée) ; `resultat.vers` du déplacement
  **est** cette destination, pas la case du piège.
- **Piège de l'ouragan** (*Hurricane Trap*) : posé en **couloir** seulement.
  Repousse **tous les héros** présents dans le couloir, à l'opposé du
  piège, jusqu'à 8 cases ou jusqu'au premier mur/meuble/piège rencontré —
  **scope assumé : les héros seulement**, aucun piège de sol de ce
  catalogue n'affecte un monstre ou un allié. Payload : `{type:
  "piege_bourrasque", piege, personnage, destination: {x, y} (le
  déclencheur), repousses: [{personnage_id, de: {x,y}, vers: {x,y}}, ...]}`
  (les AUTRES héros repoussés — chacun doit apparaître pour que leur propre
  manette explique le déplacement qu'ils n'ont pas demandé).
- **Piège d'embrasement** (*Fireburst Trap*) : marcher dessus **n'inflige
  rien tout de suite** — il s'AMORCE (`{type: "piege_amorce"}`, `degats: 0`)
  et explose au **DÉBUT DU TOUR SUIVANT du MJ** (`ResolveurTour::phaseMonstres()`,
  tout en tête) sur **toute la salle ou le couloir** où le jeton couvait :
  3 dés d'attaque de feu, **défense normale**, contre **tous les héros ET
  tous les monstres actifs** de la zone. Publié via le journal/`actions[]`
  de la phase des monstres : `{type: "piege_explosion", piege, cibles:
  [{type: "heros"|"monstre", ..., degats, pv_body_apres|vaincu}, ...]}`.
  `immunite_degat: "feu"` (Anneau de Feu, **ou désormais une potion** — voir
  plus bas) intercepte toujours avant le producteur. **Désamorçage par un
  sort** (Magic Reference Chart, relu à l'image 2026-10-08 : « discards a Tempest
  spell or any Water Spell, the trap is disarmed ») : une option de menu
  `desarmer_embrasement`, **créneau gratuit `interaction`** (« discards » rejoint
  `jeter`), une par (jeton, sort) LÉGAL : `parametres: {piege_index, piege: {x,
  y}, sort_id}`. Légal = jeton encore `amorce` dans la zone du héros ET sort
  connu, non épuisé cette quête, de nom *Tempête* ou d'élément `eau`. Le sort
  est épuisé (`disponible: false`), le jeton passe `desarme` : jamais
  d'explosion. Résultat : `{type: "piege_desarme_embrasement", piege, personnage,
  sort: {id, nom}}`. ⚠ *Tempête* est d'élément `air` dans `SortSeeder` : la règle
  le NOMME, ce n'est pas un « eau » par élément.
- La carte de trésor **« Magical Trap »** (×2 dans le deck Morcar) et
  **« Poison »** référencent chacune un piège par NOM (`piege_de_coffre`-style,
  `declencherEphemere()`) : « Magical Trap » rejoue la mésaventure du Piège
  d'embrasement **sur le fouilleur seul, sans défense** (divergence nommée —
  la salle entière reste le privilège de la version posée sur la grille) ;
  « Poison » lance 1 dé de combat, 1 crâne = 1 PV de Body. La carte
  « Nothing! » n'a pas de ligne dédiée : c'est déjà l'issue `rien`.

**Coffres renforcés** (« Reinforced Chests », livret p. 6) : AUCUN changement
de contrat — c'est déjà la règle de **tous** les coffres depuis le
2026-10-02 (« Chests and the supply crate are searched AT CONTACT ») : un
héros adjacent fouille le coffre lui-même (sa table), un héros non adjacent
fait « Fouiller — trésor » (le deck ordinaire). Les deux coexistaient déjà.

**Cinq potions** (`boite: "wizards_of_morcar"`) : trois en boutique (Potion
de résistance au feu/de prédisposition magique/de résistance à la magie,
300/400/300 po — en rayon dans toute campagne : le marché ne filtre pas par
`boite`, décision de René du 2026-10-09),
deux en carte de trésor SEULEMENT, jamais achetées (Potion d'alchimie,
Potion de charme — `rarete: "unique"`). `MoteurPotions::boire()` gagne trois
effets : `second_sort_par_tour` (potion) rejoint le nœud *Réserve arcanique*
et la Baguette de Rappel comme TROISIÈME source du même bonus
(`bonus_sort_utilise` — jamais trois sorts cumulés) ; `annule_prochain_sort_degats`
annule le prochain sort de Dread à dégâts de BODY (`MoteurDread::sortDreadDegats()`,
AVANT `immunite_degat`, pour les sorts sans `type_degat` comme *Death Bolt*) ;
`transmute_equipement_en_or` (Potion d'alchimie) défausse la première pièce
d'équipement du buveur contre de l'or — **choix non exposé au joueur**
(aucun paramètre d'API, auto-sélection : la première pièce, portée d'abord
— déséquipée au passage —, sac ensuite ; aucune → `transmute: {piece: null,
or: 0}`, annoncé). L'or va à la bourse commune (`groupe.or` + 100), annonce :
ligne `usage_objet`. La **Potion de charme**
(`rabais_recrutement_mercenaire: 25`, `recrutements_a_rabais: 3`) se boit **au
hub seulement** (`POST /groupes/{identifiant}/potions/boire-au-hub`). Elle écrit
un ÉTAT DURABLE sur le héros (`personnages.recrutements_a_rabais` += 3,
`rabais_recrutement_po` = 25 — migration `2026_10_08_100000`), que `POST
/groupes/{identifiant}/mercenaires` consomme UN par recrutement, dans la même
transaction que l'or : 25 po de moins, jamais davantage. Publié sur `/moi` :
`rabais_recrutement: {restants, po}` et `consommables[].boire_au_hub`. ⚠ Première
version fausse (remise permanente tant que la fiole était possédée), corrigée le
2026-10-08.

**Artefact Drakehide Cuirass** (*Cuirasse de Peau de Dragon*) : armure non
métallique, +1 dé de défense (`des_defense`, clé de PIÈCE — `bonus_des_defense` n'est
lu que sur les potions, les buffs et les améliorations de Forge, jamais sur une pièce :
corrigé le 2026-10-09), **déplacement
FIXE de 8 cases** (`deplacement_fixe`, nouveau — remplace tout le calcul
base+1d6+Raquettes+Bottes+menace, lu au seul point qui calcule ET persiste
le jet du tour), interdite au Magicien (`objets.classe_interdite`, nouvelle
colonne, migration additive — un VETO absolu, premier contrôle de
`Equipement::estAccessible()`). **Urdyn the Unmaker reste NON porté** : son
bonus contre Dreadshifter/Golem spécifiquement suppose ces deux monstres au
catalogue (capacité *Ambush*, hors de ce chantier) et un mot-clé de bonus
conditionné au TYPE de monstre adverse qui n'existe pas encore.

### Épreuves — les ancrages à JET D'ATTRIBUT (2026-08-24)

**EtatGroupe.carte** gagne `epreuves: [{x, y, nom, description, attribut,
difficulte, tentee_par: [ids]}]`, quatrième couche de `cartes.grille` au même
niveau que `leviers`/`pieges`/`mobilier`, soumise au **même brouillard** que le
mobilier (une salle non découverte n'expose rien).

Une épreuve est un ancrage auquel un héros **au contact** tente un jet d'attribut.
⚠ **C'est par elles que le moteur émet enfin des jets de contexte `savoir` et
`social_peur`** : depuis la suppression de `MenuChoix` (2026-08-18) il n'en
produisait plus qu'un seul, « Fouiller la zone » (Mind, `perception`), si bien
que six talents de la grille — *Intimidation*, *Érudition*, *Prestance*, *Beau
parleur*, *Méditation*, *Cartographe* — ne se déclenchaient **jamais** en partie.

- Option `epreuve_{index}`, de **type `jet`** — c'est délibéré : `resoudreJet()`
  applique alors gratuitement l'avantage de contexte (`avantage_jet_mind`) et la
  relance (`relance_jet_mind_rate`).
- **Une tentative par héros**, réussie ou non (`tentee_par`) : le prix réel est le
  créneau d'ACTION, et les compagnons gardent la leur.
- Sept effets, vocabulaire fermé `App\Engine\MotsClesEpreuve` (registre vérifié
  dans les deux sens, lecteur déclaré confronté à son fichier) : `or`, `objet`,
  `parchemin`, `soin_groupe`, `retire_condition`, `desarme_pieges_salle`, et
  depuis le lot First Light C (2026-09-30) `oracle` — la SEULE qui paie sur
  l'ÉCHEC autant que sur la réussite (Bénédiction / Malédiction de l'Oracle,
  voir §entites[].benediction_oracle plus bas) : `resultat.oracle` vaut
  `"benediction"` ou `"malediction"` selon l'issue du jet.
- `epreuves.exige_placement` est une **précondition de POSE**, distincte de
  l'effet : l'*Autel fêlé* ne se pose que dans une salle contenant un piège.

### Symboles de la carte et légende (2026-08-27)

**EtatGroupe.carte** gagne `leviers: [{x, y, difficulte}]`.

⚠ **`levier_id` N'EST PLUS PUBLIÉ** (arbitrage de René, 2026-09-11). Il l'était,
alors que la PORTE, elle, n'annonce que le *type* de son verrou (`verrou: "levier"`)
et jamais lequel l'ouvre. Le joueur lisait donc des identifiants qui ne se
raccordaient à rien — la moitié d'un appariement, ce qui est pire que zéro ou que
deux. On retire la moitié visible : on découvre quel levier ouvre quelle porte
**en l'actionnant**, comme au plateau. L'appariement reste côté serveur
(`ResolveurTour::resoudreActionnerLevier()` lit `verrou.levier_id`), où il est
re-validé — la liste blanche n'a jamais eu besoin de passer par le client.

⚠ Cette couche n'était publiée **nulle part** : aucun levier n'était donc dessiné
sur aucune des deux cartes. Sans conséquence tant qu'aucun n'était posé, mais
depuis qu'en forcer un demande un jet de Body et qu'une salle peut ne tenir qu'à
cette porte, c'était un mécanisme **invisible** qui verrouille le donjon —
l'option n'apparaît qu'au contact, et rien ne disait où aller le chercher.

- **Brouillard** : une entrée de levier ne porte pas sa salle (`{x, y}` publiés,
  format d'origine), elle est **déduite des coordonnées**. Un levier de **couloir**
  est toujours montré — un couloir n'a pas d'index de salle et n'est jamais
  « découvert », le cacher rendrait le mécanisme introuvable.
- ⚠ `difficulte` est la difficulté **effective**, passée par
  `DifficulteBody::plafonnee()` exactement comme dans `MenuMoteur`. Publier la
  valeur brute ferait annoncer « difficulté 3 » sur la carte à un groupe à qui le
  menu proposera « difficulté 2 ».

**Mur de Glace (2026-09-17).** **EtatGroupe.carte** gagne `glace: [{x, y, cranes}]`
— la couche `carte.grille['glace']` posée en cours de quête par le sort du boss
(`MoteurDread::sortDreadMurDeGlace()`), **jamais** le catalogue `terrains`.

⚠ Elle répétait à la lettre le défaut des leviers : une couche **posée, lue par le
moteur, et publiée NULLE PART**. Un mur de glace bloquait le mouvement
(`FabriqueGrille::pour()` le range dans `$obstacles`) sans être dessiné sur aucune
des deux cartes ni connu du calcul d'accessibilité de la manette : le joueur tapait
une case derrière un mur invisible et le serveur refusait. `cranes` est le compteur
de crânes encaissés (5 le brisent — carte *Ice Wall*, doc 18 §4) : sans lui,
frapper le mur n'aurait aucun retour visible. Brouillard : même critère que les
leviers et le terrain — la case est publiée si elle n'est pas brouillée.

**Voile d'ombre (2026-10-08).** **EtatGroupe.carte** gagne `ombre: [{x, y, l, h,
jetons, jetons_max, lanceur}]` — la couche `carte.grille['ombre']` posée en cours de
quête par le sort de héros *Cloak of Shadows* (« Voile d'ombre »), **jamais** le
catalogue `terrains` ni le mobilier. Un rectangle par voile (`x`,`y` = coin haut
gauche, `l`×`h` = 3×2 ou 2×3 — taille mesurée sur le livret G1504 p. 4, voir
`MoteurOmbre`), son **compteur** `jetons`/`jetons_max` (3) et le prénom du lanceur.
Brouillard : un voile est publié si AU MOINS UNE de ses cases n'est pas brouillée,
critère de la glace et des leviers. `lanceur_id` n'est pas publié.

Ce que le voile FAIT, et qui est lu par le moteur seul (rien à recalculer côté
client) : « heroes and monsters on the tile may not attack or be attacked » —
`MoteurSorts::attaqueInterdite()` (le héros dessus : plus aucune option d'attaque
au menu, 422 au résolveur), `estInattaquable()` (le héros dessus n'est la cible d'aucun
monstre), `MoteurOmbre::contientMonstre()` (le monstre dessus n'est une cible d'aucune
arme ni d'aucun rayon, et ne frappe pas) ; « the darkness blocks line of sight into
and through it » — `FabriqueGrille::pour()` seul, via `Grille::assombrir()`. On
**marche** dessus. « At the start of the spellcaster's turn, remove a shadow token »
— à l'ouverture du tour du lanceur (une fois par round) ; un lanceur tombé perd son
jeton à l'ouverture du round ; au dernier le voile disparaît de la couche. Chaque
jeton retiré est un événement `ombre_decompte` (`{personnage, jetons, dissipee,
texte}`) au journal et au fil du combat ; un monstre qui ne frappe pas à cause du
voile est un `monstre_dans_l_ombre`. Rendu : zone sombre translucide + chapelet de
pastilles (jetons) sur la table et la manette, entrée « Voile d'ombre » dans la
légende. Hors périmètre, nommé : les attaques d'un allié ou d'un mercenaire contre
une cible sous le voile, ou depuis lui.

**Illustrations.** Pièges et épreuves publient une `image_url` depuis toujours ;
elle n'était **affichée nulle part**. Le **mobilier** n'en avait aucune — ni
gabarit de prompt, ni génération, ni champ — alors qu'une pièce se fouille et se
fracasse comme un piège se désamorce : `config/images.php` gagne le gabarit
`mobilier`, `BibliothequeImages::urlMobilier()` l'accesseur,
`images:generer --type=mobiliers` l'itération, `EtatGroupe.carte.mobilier[]` le
champ, et `PlaceholderController` son emblème (un plateau sur deux pieds — un
coffre ou un trône auraient nommé UNE pièce là où l'emblème les remplace toutes).

⚠ Les illustrations vont dans la **légende**, pas sur la carte : à 22 px sur la
manette une illustration devient une bouillie, et elle effacerait la silhouette,
qui est ce que le joueur lit d'un coup d'œil. **La forme dit la famille, l'image
dit le contenu.** Un levier n'en a pas — il n'a pas de table de catalogue.

**Levier et porte sont illustrés aussi** (2026-08-29). Ce sont les deux seuls
éléments d'une salle **sans table de catalogue** — un levier n'est qu'un id dans
la grille, une porte une arête —, donc ils sont nommés comme les **classes**, par
un libellé fixe (`catalogue/leviers/levier.png`, `catalogue/portes/{etat}.png`)
et non par `{id}-{slug}` : il n'y a aucune ligne à numéroter.

⚠ **Une image PAR ÉTAT de porte** (close, ouverte, verrouillée, dérobée) : c'est
l'état qui porte l'information, une image unique les rendrait indiscernables. Les
clés de `config('images.portes')` sont celles de `MoteurPortes::ETAT_*`, et un
test les confronte **dans les deux sens** — un état ajouté au moteur sans
illustration retomberait en silence sur l'emblème SVG, une entrée orpheline ferait
générer une image que rien n'irait chercher.

`EtatGroupe.carte.leviers[]` et `carte.portes[]` gagnent `image_url`. Chaque
entrée de `carte.portes[]` gagne aussi `embrasure: {x, y}` (§Portes &
exploration plus bas) — la case sur laquelle `DungeonGrid.vue` centre l'image.
`images:generer --type=leviers|portes` les produit.

**Sorts de Dread illustrés** (2026-10-16). Chaque carte de la magie du MJ (`sorts_dread`)
a son gabarit `sort_dread` (`config/images.php`), et son sujet est le **TYPE** de son
effet (`config('images.sorts_dread_effets')`, confronté à `MotsClesSortDread::TYPES`
**dans les deux sens**) — jamais `effet`, qui porte les dés et les crânes qu'un prompt
ferait peindre en chiffres sur la carte. `BibliothequeImages::urlSortDread()` rend
`catalogue/sorts_dread/{id}-{slug}` ou, à défaut, l'emblème `sort_dread` (un œil) : `null`
seulement quand la carte n'existe pas. Deux lecteurs, et c'est voulu : la **scène de
table** `sort` (`objets[].image_url`, pour les sorts qui jettent un dé — un sort SANS dé
n'a pas de scène, voir §`.table.scene`) et **`GET /api/guide`**, `cartes[].image_url` du
paquet `dread`, où figurent les 63 cartes du paquet. `images:generer --type=sorts_dread` (inclus
dans `tous`) les produit.

**Mobilier — emprise en MOTS** (2026-10-16). Le gabarit `mobilier` ne reçoit plus
« 3 × 2 » mais `{forme}` (`BibliothequeImages::formeMobilier()` : « une fois et demie
plus large que haut : son côté le plus long est HORIZONTAL dans l'image »), parce qu'un chiffre dans
un prompt se fait peindre sur le meuble. Il ne prend plus non plus le style à torches
(`images.style`) : c'est lui qui peignait un brasero dans la bibliothèque. Les meubles
déjà générés gardent leur ancienne image tant qu'on ne les relance pas.

⚠ **Une porte secrète non révélée n'a plus d'existence à illustrer** (2026-09-11,
§Portes & exploration plus bas) : elle ne figure plus du tout dans `portes[]`,
sa case se peint directement `m` dans `carte.cases` — un mur n'affiche jamais
d'`image_url`, il n'y a donc plus de cas particulier à documenter ici (l'ancien
déguisement `etat: "mur"` du 2026-09-10, qui vivait dans cette liste sans
illustration, est retiré avec lui).

**Une silhouette par famille**, parce que les marqueurs se côtoient dans une même
salle : figurine **ronde**, piège **carré**, épreuve **losange** doré, levier
**octogone** bleu, meuble **bloc plein** sur son emprise. Le premier marqueur
d'épreuve était un disque doré de la taille d'un jeton — sur la table il se lisait
comme une quatrième figurine entre deux héros.

Les icônes vivent dans `resources/js/components/carte/symboles.js`, lu à la fois
par le **rendu** (`DungeonGrid`) et par la **légende** (`LegendeCarte`) — une
légende tenue à part se périme au premier symbole ajouté, et ment alors avec
l'autorité d'une légende. `SymbolesCarteTest` confronte la table au catalogue dans
les **deux sens** (pièges, épreuves, mobilier) et vérifie que les deux composants
importent bien le même fichier.

**Symboles de livret — le pictogramme officiel de chaque case** (chantier symboles, René, 2026-10-24 : « les vrais symboles des livrets à la place des icônes »). Chaque famille de la carte peut afficher le PICTOGRAMME imprimé sur le livret de quête, à la place de l'icône Material Symbols. Le serveur publie `symbole_url` (`string|null`, **toujours présent**, `null` par défaut) sur :
- `carte.mobilier[]` : chaque meuble, d'après son nom de catalogue, avec **`symbole_rotation`** (`0` ou `90`, **toujours présent**) : l'image du livret dessine le meuble dans le sens de son CATALOGUE (`largeur`×`hauteur`), et la pose le couche ou le dresse au hasard. `90` quand l'emprise POSÉE (`l`×`h`) est la transposée de celle du catalogue ET qu'elle n'est pas carrée (un râtelier 1×3 posé 3×1), `0` sinon. Le client tourne le pictogramme de 90° dans son emprise ; il ne décide jamais de la rotation ;
- `carte.terrain[]` : **case par case**, selon la famille de la plaque (décidé par `EtatGroupe::terrain()`). **Une case isolée** (sans `groupe_id`) porte le sien. **Une plaque répétée** (`motif` du catalogue : Jungle, Toile, Sable) porte le sien sur **chaque case** (René, 2026-10-24 : « l'icône doit se répéter sur chaque case ») ; son `etendue` est `null`. **Un bloc fixe** (Mare, Brasier : `motif` nul) ne porte son dessin que sur son **ancre**, et ce dessin couvre l'emprise entière (`etendue`), comme un meuble sur sa silhouette ; les autres cases portent `null` ;
- `carte.pieges[]` : les états `detecte`, `desarme` et `retient` seulement. Un trou ouvert (`fosse_ouverte`), une mare d'acide et un bloc tombé se dessinent sans symbole : la silhouette EST la case ;
- `carte.portes[]` : par ÉTAT — `fermee`, `ouverte`, `verrouillee`, `secrete`, et `verrou_pierre` pour une porte de pierre encore fermée (une porte de pierre forcée n'est plus qu'une `ouverte`) ; chaque porte porte aussi **`symbole_rotation`** (`0` ou `90`, **toujours présent**) : le dessin du livret est une porte de mur HORIZONTAL (battant couché, nord-sud). `90` quand la porte relie l'EST et l'OUEST (percée dans un mur vertical), `0` au nord-sud. La décision se lit sur les deux cases de la jonction (`Grille::casesPorte()`, `MoteurPortes::rotationSymbole()`) ; le client tourne le battant comme un meuble (`SymboleCarte`, `tourne`), il ne la recalcule jamais ;
- `carte.leviers[]` ;
- `carte.escalier` : l'objet entier, `null` s'il n'y en a pas ;
- `carte.dangers[]` : les états `roule` et `actif` seulement. Un rocher arrêté (`bloc`) est un bloc plein, sans symbole, comme la Chute de blocs.

Un fichier par symbole : `public/images/livrets/{type}/{slug}.webp`, `{type}` ∈ `mobiliers`, `terrains`, `pieges`, `portes`, `leviers`, `escalier`, `dangers`, `monstres` (`BibliothequeImages::TYPES_SYMBOLE`, fermé), `{slug}` = `Str::slug()` de la clé : le nom de catalogue (`Forge des nains` → `forge-des-nains`) ou le libellé fixe (`portes/verrou-pierre.webp`, `leviers/levier.webp`, `escalier/escalier.webp`). Seul le `.webp` est servi. **Les symboles sont DANS le dépôt** (René, 2026-10-24) ; le repli reste obligatoire : sans fichier, `symbole_url` vaut `null` et le client garde l'icône d'aujourd'hui — jamais un emblème SVG, qui prétendrait « symbole manquant » là où aucun n'était attendu.

Le client **ne compose aucune URL** : il dessine la `symbole_url` reçue sur la case (tournée de `symbole_rotation` pour le battant d'une porte), ou sur l'étendue (`etendue`) qu'un bloc fixe reçoit de son ancre. ⚠ Un symbole est un **pictogramme** : il se pose SUR la carte, à l'intérieur de la silhouette de sa famille. Une **illustration** (`image_url`) est une image peinte : elle reste dans la LÉGENDE et l'aperçu de salle, à côté du symbole, jamais à sa place. Hors phase 1, sans symbole : épreuves, mur de glace, voile d'ombre. Les **monstres** n'ont pas un pictogramme de case mais un **jeton** (ci-dessous).

**Capacités d'un monstre, déjà dites** (2026-11-06). `entites[]` où `type: "monstre"` porte `capacites: [string]` — les phrases de `App\Partie\LibellesCapacitesMonstre::pour()` (« Attaque en diagonale », « Sort à volonté : Canaliser l'Effroi (sans limite d'usage) »…), affichées par la fiche de stats de la table ; `GET /api/guide` publie la même liste en `monstres[].capacites_libelles` (`capacites` reste publié brut), et le livret les formes courtes (`LibellesCapacitesMonstre::courtes()`, via `catalogue.sh`). René, en partie : « J'ai été attaqué 2 fois durant le tour des méchants, est-ce que l'un des ennemis pouvait m'attaquer en diagonale ? Si c'est le cas, il faudrait l'afficher dans les détails du monstre » — « partout où on affiche les stats des monstres ». La fiche n'en montrait aucune, et le Guide (`compendium.js`) comme le livret (`generer.py`) tenaient chacun leur copie des libellés, retirées. Un mot de génération (`reserve_a_son_theme`) n'est jamais montré (`MASQUES`).

**Jeton de monstre** (chantier jetons, 2026-10-29). `entites[]` où `type: "monstre"` porte `symbole_url` (`string|null`, **toujours présent**) : le jeton imprimé sur le livret (une tête dans un cercle), décidé par `BibliothequeImages::urlSymboleMonstre($nom_base)`. Sa clé vient de `config/symboles_monstres.php` (`cles`, par NOM DE CATALOGUE : une variante nommée — Gragor, Borokk — pointe vers le jeton de sa figure) ; un monstre absent de cette table a pour clé le slug de son `nom_base`. Sans fichier, `null` : le jeton garde son apparence d'aujourd'hui (portrait ou icône). Quand le champ est là, le client dessine l'image à 100 % du jeton, avec l'anneau de la famille par-dessus. Un monstre non révélé n'est pas publié du tout : son jeton ne fuit pas plus que sa position.

**Jeton OVALE (chantier jetons phase 3, 2026-10-29).** Deux champs, **toujours présents** sur chaque figure de monstre, décidés par le serveur (`EtatGroupe::symboleDeMonstre()`) : `symbole_forme` (`"ovale"` | `"rond"` | `null`) et `symbole_rotation` (`0` | `90`). `ovale` quand le livret dessine le jeton en ovale 2:1 — une figure 1×2 (`config/symboles_monstres.php`, `ovales`, par NOM DE CATALOGUE) ; `rond` pour les autres jetons ; `null` sans fichier, comme `symbole_url`. `symbole_rotation` vaut `90` quand un jeton `ovale` est posé sur une emprise VERTICALE (`h > l`), car le fichier est horizontal ; `0` sinon, et toujours `0` pour un jeton rond. Le client dessine un jeton `ovale` qui couvre 85 % de son emprise dans chaque sens, sur ses deux cases (anneau de la famille par-dessus), tourné de `symbole_rotation` comme un meuble (`SymboleCarte`) ; il ne décide jamais de la forme ni de la rotation. Un jeton `rond` garde le gabarit rond (70 % de la case, centré), y compris sur une figure 1×2.

**Jeton TUILE (2026-10-29, plan des restes lot D).** `symbole_forme` vaut `"tuile"` pour une figure que le livret représente par une **tuile** et non par une tête dans un anneau : le *Spawnling* de Delthrak (`Rejeton putride`, F9907 PDF 7, une case, fichier carré) et le **Golem Cœur-de-Forge** (F9907 PDF 12, **deux cases**, fichier 2:1 — son emprise est passée à 1×2, René 2026-10-29). Décidé par `config('symboles_monstres.tuiles')`, lu par `BibliothequeImages::formeSymboleMonstre()`. `symbole_rotation` suit la règle de l'ovale : `90` pour une tuile de deux cases posée debout, `0` sinon. Le client pose une tuile de deux cases comme un ovale (sur ses deux cases) et n'arrondit que ses coins (`.jeton-tuile`). Sans fichier, `symbole_forme` vaut `null` comme pour les autres formes.

**Jetons des ALLIÉS et des CAPTIFS (2026-10-30, René « Oui »).** Les entités `type: "allie"` et `type: "captif"` portent elles aussi `symbole_url`, `symbole_forme` (`"rond"` | `"tuile"` | `null`) et `symbole_rotation` (toujours `0`), **toujours présents**, décidés par `EtatGroupe::symboleDAllie()` d'après `config('symboles_allies.jetons')` : les quatre mercenaires (légende des Mercenaires de The Frozen Horror, F5815 PDF 7), Sir Ragnar de Morcar (G1504 PDF 22), les TUILES du Prospecteur et de la Princesse Millandriel (F7539 PDF 4) ; le Raptor apprivoisé et le squelette Hearthkin reprennent le jeton de la figure du bestiaire que leur texte nomme (`monstres/raptor`, `monstres/skeleton`). Les autres (Ogre mercenaire, Loup, Croc-sabre, Gothar) ont `null` et une raison écrite : le client garde leur portrait. Un captif porte déjà le jeton qu'il gardera allié ; seul l'anneau change (ambre, puis bleu). Les fichiers propres aux alliés vivent sous `public/images/livrets/allies/` (type `allies` de `BibliothequeImages::TYPES_SYMBOLE`).

**Le bouton « i »** ouvre la légende sur les deux écrans (coin de la carte à la
table, en-tête de la feuille de déplacement sur la manette). Elle ne liste que ce
qui est **sur cette carte** : une légende qui décrit sept pièges quand la salle en
contient un se lit comme une documentation, et on cesse de l'ouvrir.

### Aperçu de salle (table, 2026-08-29)

**EtatGroupe.carte** gagne `salles: [{index, x, y, largeur, hauteur}]`.

⚠ **Les salles DÉCOUVERTES seulement.** `cases` est déjà masqué par le
brouillard ; publier tous les rectangles donnerait le nombre, la taille et la
position des salles jamais ouvertes — le brouillard contourné par la porte de
derrière.

**Le contour de salle a été retiré** (René, 2026-09-11, le jour même où il avait été
posé — front seul, **payload inchangé dans les deux sens**). `salles[]` reste publié et reste
filtré par le brouillard : il sert le rendu des salles, pas un trait de contour. Ce qui rend
une salle lisible est le CONTRASTE sol/roche, pas un cerne.

La table gagne un second bouton à côté de la légende : la légende explique les
**symboles**, l'aperçu énumère le **contenu** de la salle où se tient le héros
actif — figurines (avec le `nom_base` de catalogue sous le nom habillé par
l'IA), mobilier, épreuves, pièges connus, leviers et issues, chacun avec son
illustration. Il suit le tour de jeu tout seul ; le narrateur ne sélectionne
rien.

⚠ Il **retient** le dernier héros actif : pendant la phase des monstres aucun
héros n'a la main, et le panneau clignoterait à chaque fin de tour, précisément
quand la table regarde ce qui se passe dans la salle.

⚠ `App\Partie\Salles::indexDe()` est le **point de passage unique** de « quelle
salle contient cette case ? ». La question était posée à **six** endroits, chacun
avec sa boucle (deux dans `ResolveurTour`, une dans `DemarreurQuete`, une dans
`AssembleurCarte`, la closure du brouillard et le filtre des leviers dans
`EtatGroupe`). Toutes disaient la même chose, ce qui est le risque : la règle est
trop simple pour qu'on remarque qu'une copie a dérivé.

### Jets de Body — trois emplois neufs, et un plafond

⚠ **Aucune difficulté de Body ne dépasse jamais le meilleur `attribut_body` des
héros engagés** (`App\Partie\DifficulteBody`, René 2026-08-24) : un jet que la
compagnie ne peut mathématiquement pas gagner n'est pas un obstacle, c'est une
impasse déguisée en choix. ⚠ La valeur **brute** est stockée (catalogue, levier),
le plafond s'applique à la **génération du menu** — il monte quand un héros
achète *Colosse*, il descend quand le costaud s'en va.

- **Repousser** — option `repousser_{instance_id}`, type `poussee`. Difficulté =
  les **PV de Body du CATALOGUE** de la créature (jamais ses PV courants : un boss
  blessé n'est pas plus facile à bousculer). Réussite : la figure recule d'une
  case sur l'axe héros → monstre. ⚠ **Aucun piège n'est déclenché** sous elle.
  Une tentative par héros et par monstre. ⚠ **Le résultat publie POURQUOI** (2026-10-17) :
  `motif` = `jet_rate` (le jet n'atteint pas le requis — `jet.issue` = `reussite_mixte` pour
  un « raté de peu », jamais une réussite : P4 tranchée) ou `case_bloquee` (jet réussi, mais la
  case de recul est occupée ou hors plateau : le résolveur ne déplace RIEN) ; `null` quand la
  figure recule. Le fil écrit « 3 succès sur 4, raté de peu — Gobelin ne recule pas » à partir de
  `jet.succes`, `jet.difficulte`, `jet.issue` et `motif`. Le prédicat de recul libre est UN seul,
  `App\Partie\Poussee::reculLibre()`, lu par le menu (`ciblesRepoussables()`) et par le résolveur.
- **Fracasser un meuble** — option `detruire_mobilier_{index}`, type `jet` Body,
  difficulté `mobiliers.difficulte_destruction` (⚠ `null` = **indestructible**).
  La pièce cesse de bloquer mouvement ET vue ; si elle était **fouillable**, elle
  rend **une dernière fouille** à son destructeur, même déjà vidée par le groupe.
- **Attaquer un meuble** (2026-10-04, PAS un jet de Body — ce n'est PAS le même
  bullet que ci-dessus) — option `attaquer_mobilier_{index}`, type
  `attaquer_mobilier`, offerte quand `mobiliers.pv_body` n'est pas `null`
  (Crystal Cluster, Haut Autel, Coffre du Dread). Troisième voie de
  destruction : le meuble s'épuise **au combat**, comme un monstre — pas de
  tentative limitée par héros, retentable sans limite tant qu'il tient encore.
  Dés d'attaque = `personnage.des_attaque` (la classe/l'arme/les talents
  passifs, PAS les bonus conditionnels — Furie, flanquement… —, qu'aucune
  source de ce meuble n'évoque) ; dés de défense = `mobiliers.defense_dice`
  (`0` est une vraie valeur : le Crystal Cluster « cannot defend ») ; le meuble
  défend avec les boucliers **BLANCS** (seule couleur sourcée pour ce
  mécanisme, G1504 p. 10 — « counting the white shields scored »). Réponse
  `{type: "attaque_mobilier", mobilier, des_attaque, des_defense, touches,
  boucliers, degats, pv_body_avant, pv_body_apres, detruit, faces_attaque,
  faces_defense, face_touchante, face_defensive}` — même forme qu'une attaque
  de monstre, journalisée (`JournalCombat::attaqueMobilier()`) et mise en
  scène à la table (`SceneDeTable::attaqueMobilier()`) comme un combat
  ordinaire, le meuble en défenseur. ⚠ **S'arrête à la carte** : la pièce
  cesse de bloquer mouvement et vue (`FabriqueGrille::pour()`, la boucle
  UNIQUE) et disparaît de `EtatGroupe.carte.mobilier[]` comme une pièce
  fracassée ; un déclenchement de GABARIT DE QUÊTE (le sorcier qui jaillit du
  Coffre du Dread, la quête gagnée à la chute du Haut Autel) est hors du
  périmètre de ce lecteur générique. **Exception (2026-10-09)** : si le meuble
  est l'**élément désigné de l'objectif** (`quete.objectif = "detruire_element"`),
  sa destruction **termine la quête sur-le-champ** (`ResolveurTour::terminerQuete()`,
  point de passage unique des fins de quête) : la réponse porte alors
  `objectif_detruit: {nom, texte}` (texte de fin du livret, traduit, aussi
  diffusé en narration et écrit au journal `systeme`/`objectif_detruit`) et
  `quete: {etat: "terminee", or_butin, niveaux, …}` — la même forme qu'une fin
  par vote. « Remove all remaining monsters from play » : la quête terminée,
  les monstres restants quittent le jeu avec elle (aucune instance n'est
  modifiée, comme à toute victoire). Le groupe est au hub, la clôture de
  campagne s'ouvre (jalon `boss_final`).
- **Forcer un levier** — l'option `actionner_levier` demande désormais un **jet de
  Body** (difficulté du levier, 1-3) et **coûte le créneau d'ACTION** : ce n'est
  plus une interaction gratuite. ⚠ **Retentable sans limite**, contrairement aux
  épreuves — c'est ce qui autorise une salle à ne tenir qu'à ce levier sans jamais
  se sceller. ⚠ **Retentable tant qu'il reste une porte à ouvrir** (2026-10-09) : un
  levier **déjà forcé** (toutes ses portes ouvertes) reste visible sur la carte mais
  n'est plus offert par le menu, et un `POST choix` sur lui est refusé (422, « Ce
  levier a déjà été actionné : la porte qu'il commande est ouverte. »). Décidé par
  `MoteurPortes::levierAOuvrir()`, le même prédicat pour le menu et le résolveur.
  ⚠ **`portes_ouvertes`** (payload `actionner_levier`, `force: true`) NOMME toutes les
  portes que le geste ouvre — celles du levier ET leurs jumelles de seuil, que
  `MoteurPortes::ouvrir()` entraîne avec elles — jamais une liste vide sur une
  réussite.

- **EtatGroupe.carte** gagne `mobilier: [{x, y, l, h, nom, bloque_mouvement,
  bloque_vue, pv_body, defense_dice, pv_restants, symbole_url, symbole_rotation}]` (`symbole_rotation` : voir §Symboles de livret) — l'ancre `(x, y)` est le
  coin haut-gauche de l'emprise (l×h), même convention que `cellulesEmprise()`.
  Contrairement aux pièges, un meuble n'a pas d'état « caché » : il est
  simplement soumis au même **brouillard de guerre** que le reste de la salle
  (une salle non découverte n'expose aucun de ses meubles).
  ⚠ `pv_body`/`defense_dice`/`pv_restants` (2026-10-04) sont `null` pour un
  meuble ORDINAIRE (pas une barre de vie qu'il n'a pas) ; pour un meuble
  attaquable, `pv_restants` est la DÉCISION publiée par le serveur (déjà
  décomptée des coups portés), jamais à recalculer côté client.
  ⚠ **Sans salle, publié via la case** (2026-10-06) : un mur magique posé EN
  QUÊTE (`MoteurMobilier::poserMurMagique()`, Wall of Stone) peut tomber en
  COULOIR, qui n'a pas d'index de salle — comme un levier de couloir, il
  s'affiche dès que sa CASE quitte le brouillard, pas dès que « sa » salle
  (inexistante) est découverte.
- `fouillable` (catalogue) **n'est lu par aucun système aujourd'hui** — la
  fouille du mobilier est un chantier séparé (doc 17 §4) : `DeckFouille`
  raisonne en salle, pas en case, et le piège de coffre impose un ordre
  fouille-pièges-avant-trésor que le moteur ne vérifie pas encore. Le champ
  n'apparaît donc volontairement pas dans le payload — pas de fonctionnalité
  à laisser croire livrée côté client.

## Portes & exploration (doc 14 §3.1/3.2/3.3 — tout passe par les menus)

L'état des portes vit dans la carte de la quête (`cartes.grille.portes` :
`{x, y, cote: "e|s", etat: "fermee|ouverte|verrouillee|secrete", verrou?, revele?}`).
Une porte vit sur une **ARÊTE** (cloison) entre la case `(x,y)` et sa voisine EST
(`cote:"e"` → `(x+1,y)`) ou SUD (`cote:"s"` → `(x,y+1)`), **activable des deux
côtés** — ce champ ne change pas.

⚠ **Une porte NON `ouverte` bloque désormais sa CASE, EN PLUS de son arête**
(René, 2026-09-11, après avoir joué : « la porte doit être centrale à sa case,
bloquant l'entrée dans sa case tant qu'elle n'est pas ouverte »). Des deux cases
que sépare l'arête, UNE est l'**embrasure** — celle qui appartient à l'anneau de
mur d'une salle (`carte.salles`, mur compris), c'est-à-dire la case que le mur a
réellement cédée pour ouvrir le seuil ; l'autre reste un simple sol de couloir
(ou, pour une jonction MITOYENNE, l'intérieur immédiat de l'autre salle) et n'a
jamais été un mur. `Grille::caseEmbrasure()` tranche laquelle des deux avec ce
rectangle ; le calcul n'a PAS lieu deux fois — chaque entrée de `portes[]` publie
directement `embrasure: {x, y}` (ci-dessous), pour que `DungeonGrid.vue` (rendu)
et `DeplacementSheet.vue` (miroir client du pathfinding) lisent la même case au
lieu de re-dériver la règle chacun de son côté.
Non `ouverte`, l'embrasure devient **inoccupable** (pathfinding) et **opaque**
(ligne de vue) **des DEUX côtés** — corollaire assumé (René, 2026-09-11) : avant
ce correctif, seule l'arête protégeait le pas VENU DU COULOIR ; rien ne protégeait
le pas venu de L'INTÉRIEUR de la salle, et un héros pouvait s'y tenir. `ouverte`,
elle redevient un sol ordinaire : on la traverse et on voit à travers, et **la
salle derrière se révèle** (comme toute ouverture de porte, `revelerDerriere()`).
Aucun coût de déplacement n'est introduit par l'embrasure elle-même.

**Codes de case (`carte.cases`)** : `m` mur, `s` sol, `b` **brouillard** (plus de
case `p` : la porte est une arête, rendue sur le bord entre deux cases).
`EtatGroupe.carte` applique un **brouillard de guerre** : ne sont dévoilées que les
salles **découvertes** (on y est entré — `decouvrirSalle`) plus ce qu'on atteint
depuis elles par des portes **ouvertes** ; tout le reste (salles non découvertes,
couloirs derrière une porte fermée) est renvoyé en `b`. Les portes dont la case est
sous brouillard sont **retirées de `portes`** (pas de cadenas/jeton à travers le
voile). Purement cosmétique — le moteur travaille toujours sur la carte réelle. La
disposition est un **arbre 2D branchu** (couloirs à 2 voies, une seule porte par bord
de salle) ; `cartes.grille` porte aussi `salles[]` et `aretes[]` (métadonnées de
tracé, non servies dans le payload).

⚠ **Salles ACCOLÉES par défaut, un seul battant (René, 2026-09-11)** —
`AssembleurCarte::accolerSallesMitoyennes()` glisse désormais PAR DÉFAUT chaque
salle-feuille mur contre mur avec sa parente (« dans le jeu original il n'y a
pas de case pour relier deux salles ») ; les vrais couloirs ne subsistent que
pour les salles non-feuilles et celles qu'un chevauchement empêche d'accoler.
Sur une jonction ainsi devenue MITOYENNE, `portes[]` ne compte plus qu'**UNE**
entrée au lieu de deux — la case de seuil que se partageaient les deux anciens
battants encadrants n'existe plus, un seul suffit sur l'arête commune, et c'est
elle qui EST l'embrasure des deux salles à la fois (elles se touchent
exactement sur cette case). Le format d'une entrée de `portes[]` ne change pas ;
seul le **nombre** d'entrées partageant un `jonction` passe de 2 à 1 pour ce cas.
`carte.aretes[i].porte_a` et `.porte_b` valent alors les MÊMES coordonnées (pas
de second bout à publier). Une porte SECRÈTE peut désormais elle aussi être
mitoyenne — un passage dérobé directement dans un mur partagé entre deux
salles, plus fidèle au plateau qu'un cul-de-sac de couloir ; sa case se peint
en roche (ci-dessous) identiquement tant qu'elle n'est pas trouvée.

- **EtatGroupe.carte** gagne `portes: [{x, y, cote, etat, embrasure: {x, y} | null, arete, verrou?, image_url?}]` —
  (`embrasure: null` et `arete: true` pour une porte sur une arête, carte construite : voir « Géométrie » plus bas) —
  une porte connue est rendue comme une porte, centrée sur sa case `embrasure`
  (§Symboles de la carte et légende plus haut), une `verrouillee` porte un
  cadenas (`verrou` = type du verrou).
  ⚠ **Une porte `secrete` non révélée n'est TOUJOURS PAS retirée du payload
  sans rien pour la remplacer** (ça, c'est le défaut du 2026-09-04 — toujours
  corrigé) — mais depuis que la porte bloque sa CASE (2026-09-11), le correctif
  a changé de forme. La version du 2026-09-10 la publiait déguisée en mur
  (`etat: "mur"`, un état d'affichage jamais persisté). **Cette version-là est
  retirée à son tour** : une porte `secrete` non révélée n'a maintenant
  **aucune entrée dans `portes[]`** — ni `mur`, ni rien —, exactement comme un
  mur de roche ordinaire. Ce qui portait l'information est désormais
  `carte.cases` lui-même : sa case d'embrasure y est peinte **`m`**, au même
  titre que n'importe quel mur, **avant** l'application du brouillard (pour
  qu'elle en suive exactement les mêmes règles d'affichage — silhouette d'un
  mur qui borde une case visible, mur qu'un héros touche…). ⚠ Ancienne
  distinction résiduelle, désormais **éliminée** : le mur-déguisement gardait
  une entrée dans `portes[]` qu'un mur ordinaire n'a jamais ; en ne publiant
  plus AUCUNE entrée pour ce cas, il n'y a plus rien à comparer — la porte
  secrète non trouvée est rigoureusement indiscernable d'un mur, y compris en
  comptant les entrées.
- **MIROIR — l'habillage du passage secret** (The Mage of the Mirror, F7539 PDF 3, René 2026-10-29) : `carte.portes[].habillage` (`"miroir"|null`, **toujours présent**). Sous le thème `mage_du_miroir`, `AssembleurCarte` le pose sur toute porte secrète à sa création, et la carte le garde : le serveur le lit sur la PORTE, jamais sur le thème. Aucune règle neuve — il se trouve, s'ouvre et se franchit comme tout passage secret, et n'est publié qu'une fois révélé, comme lui. Le menu dit « Ouvrir le miroir » au lieu de « Ouvrir la porte » (même option `ouvrir_porte`). `symbole_url` d'un miroir non ouvert cherche `portes/miroir.webp` et ne prête JAMAIS le dessin de la porte fermée : les cartes du livret ne le dessinent pas (elles écrivent « MIR », F7539 PDF 17), donc il vaut `null` et le client peint une teinte d'argent (`DungeonGrid`, ligne dédiée de la légende). Ouvert, c'est un passage ouvert ordinaire.
- Une fois la fouille réussie, `MoteurPortes::revelerSecretes()` passe l'entrée à
  `{etat: "fermee", revele: true}` — **pas** `"ouverte"` (arbitrage de René,
  2026-09-11 : « un passage secret trouvé devrait l'afficher comme une porte
  fermée, on peut maintenant interagir avec pour l'ouvrir » — trouver et
  franchir sont deux actes distincts, comme au plateau ; sans ça, un seul jet
  de Mind révélait la salle ET son coffre sans qu'on ait eu à s'en approcher,
  puisque toute ouverture de porte révèle la salle derrière). `revele: true`
  reste posé : c'est lui qui distingue une porte trouvée d'une porte
  ordinaire, une fois l'état sorti de `secrete`. La publication suit alors la
  branche normale (`portes()`) et l'affiche comme une porte fermée, avec sa
  case d'embrasure de nouveau franchissable dès qu'elle s'ouvre.
- **Fouiller la zone** (option `fouiller`, type `jet`, Mind difficulté 1) : un seul
  jet réussi révèle les **pièges cachés** ET les **portes secrètes** (qui deviennent
  des portes fermées, ouvrables) de la **salle ou du couloir** du fouilleur, en
  entier — **sans rayon ni ligne de vue** (René, 2026-09-27 ; c'était un rayon de 3
  cases filtré par la vue). Une porte en fait partie si l'une de ses deux cases y
  tombe. `App\Partie\ZoneFouille` est le point de passage unique. Echo :
  `pieges_reveles`, `portes_revelees` (forme inchangée).
  ⚠ **`issue` sans ambiguïté** (2026-10-09, verdict Morcar § 2) — pour les fouilles de
  zone (`fouiller`, `fouiller_pierre`), `issue` dit ce que la RECHERCHE a donné :
  `reussite` = quelque chose a été trouvé (`a_trouve: true`) ; `rien` = le jet a réussi
  et ne trouve rien (`succes: true`, `a_trouve: false`) — avant, ce cas portait
  `issue: reussite` et se lisait comme une découverte ; `echec` = le jet a raté (rien
  trouvé, `succes: false`). `succes` reste le résultat brut du dé. Le temps fort du
  narrateur suit : `rien` → `fouille_rien`.
- **Verrous** (doc 14 §3.3) :
  - `cle` : option `ouvrir_porte` (id `ouvrir_porte_{x}_{y}_{cote}`) au contact d'une porte
    verrouillée, offerte si le héros possède l'objet-clé → la porte s'ouvre (persistant) ;
  - ⚠ **Une option PAR porte fermée adjacente** (2026-10-17, décision de René en partie
    réelle) : un héros dans un coin entre DEUX portes closes en voit deux, et chacune ouvre
    la SIENNE (`parametres.porte` la désigne). La liste est lue en UN point,
    `MoteurPortes::portesFermeesAdjacentes()` : le menu l'offre, le résolveur n'accepte
    que ce qu'elle contient (422 « Aucune porte fermée adjacente » sinon). Une porte
    secrète non trouvée n'y figure JAMAIS (c'est un mur pour le héros) ;
  - ⚠ **Libellé : la DIRECTION, seulement quand elles sont plusieurs** (2026-10-17,
    décision de René). Une seule porte offerte ce tour (tous gestes confondus) : libellé
    INCHANGÉ — « Ouvrir la porte », « Ouvrir la porte (clé) », « Bénédiction de l'Oracle —
    révéler la salle », « Pousser la porte de pierre — N dés… ». Dès que PLUSIEURS portes
    sont offertes, chaque libellé de porte porte la direction de SA porte vue de la case
    du héros : « au nord », « au sud », « à l'est », « à l'ouest » (`Rayon::DIRECTIONS`,
    le seul vocabulaire cardinal), p. ex. « Ouvrir la porte à l'ouest (clé) ». Le serveur
    décide ce mot ; l'IA n'habille JAMAIS un libellé mécanique (prix, dés, direction),
    et la publication des menus ne réécrit pas `libelle` (`GenererMenu::publier()`).
  - `monstres_vaincus` : ouverture **automatique** quand les instances désignées sont
    vaincues (hook post-combat) — aucune action joueur ;
  - `levier` : option `actionner_levier` (id `actionner_levier_{x}_{y}`) au contact d'un
    levier (`cartes.grille.leviers`) → **jet de Body** (difficulté du levier, plafonnée) ;
    réussi, il ouvre la/les porte(s) liée(s) par `verrou.levier_id` et révèle ce qu'il y
    a derrière. ⚠ Coûte le créneau d'**action** depuis le 2026-08-24 (c'était une
    interaction gratuite), et se **retente** sans limite ;
  - `pierre` (Against the Ogre Horde p. 4, lot B, 2026-10-02) : option
    `forcer_porte_pierre` (id `forcer_porte_pierre_{x}_{y}_{cote}`, une par porte de
    pierre adjacente), offerte
    au contact d'une porte de pierre **uniquement si le héros lance au moins
    2 dés d'attaque DE BASE** (`personnage.des_attaque`, valeur à mains nues
    de la classe — JAMAIS l'arme en main ; un magicien, 1 dé, ne voit jamais
    cette option). Coûte le créneau d'**action**. Résolution : le héros lance
    ses dés d'attaque de base comme des dés de combat ; **2 crânes ou plus**
    ouvrent la porte **pour de bon** (persistant, comme toute autre porte) ;
    sinon rien ne change, retentable à un tour suivant. Réponse
    `{type: "forcer_porte_pierre", porte, des_lances, faces, cranes, reussi}`.
    ⚠ **Posée UNIQUEMENT sur une arête de BOUCLE** de la carte (jamais
    l'arbre couvrant) — par construction, les deux salles qu'elle relie sont
    déjà connectées autrement, donc une porte de pierre ne peut **jamais**
    être le seul chemin vers l'objectif, quel que soit le groupe. Au plus une
    par carte, et seulement si le thème de bestiaire du groupe inclut
    `horde_ogre`. `EtatGroupe.carte.portes[]` publie `verrou: "pierre"` comme
    tout autre type de verrou (§Symboles de la carte et légende) — aucune
    illustration dédiée, elle reste une porte `fermee` ordinaire tant qu'elle
    n'est pas ouverte.
- **Souris familière, option `lacher_souris`** (The Crypt of Perpetual Darkness, G1798 quête 2 note B, chantier
  EXT-CRYPTE 2026-10-23 ; icône `pets`) : offerte sur CHAQUE porte fermée adjacente (id `lacher_souris_{x}_{y}_{cote}`,
  `parametres.porte`) tant qu'un héros porte une souris utilisable (`Equipement::ligneSouris()`, un objet `charges: 1`).
  Interaction LIBRE, comme la Bénédiction de l'Oracle : la porte reste close, et la salle derrière se DÉCOUVRE sans
  que `revelerSalle()` ne réveille ses dormants (la différence avec l'Oracle, écrite). Le message nomme les monstres et
  les meubles de la salle derrière. Une charge est dépensée ; la souris se brise à zéro (journalisé). Réponse
  `{type: "lacher_souris", porte, salles_revelees, monstres, meubles, souris_epuisee}`.
- **Bénédiction de l'Oracle, option (a)** (First Light, FL-Q p. 6, lot C
  2026-09-30) : option `oracle_salle` (id `oracle_salle_{x}_{y}_{cote}`),
  offerte **à la place** de — et en plus de — `ouvrir_porte` sur CHAQUE porte
  fermée adjacente (une option par porte, `MoteurPortes::portesFermeesAdjacentes()`,
  close OU verrouillée, sans la clé ; jamais une porte secrète non trouvée) si le
  héros porte `benediction_oracle`. `App\Partie\MoteurPortes::ouvrir()` n'est
  **jamais appelé** : la porte reste close, seule la salle derrière se révèle
  (même `revelerDerriere()`/`sallesAdjacentesPorte()` que toute ouverture).
  Interaction LIBRE (notre arbitrage), dépense la Bénédiction. Réponse
  `{type: "oracle_salle", porte, salles_revelees, benediction_oracle: false}`.
- **Fouiller — trésor** (option `fouiller_tresor`, type `fouille_tresor`) : action
  SÉPARÉE, offerte dans une **salle « vide »** (rencontres nettoyées) **non encore
  fouillée**. On **pioche une carte de fouille**, à la HeroQuest : le deck est bâti
  au démarrage de la quête depuis `gabarits_quete.structure.deck_fouille` et pioché
  **sans remise** (`quetes.deck_fouille`, index 0 = sommet) — la composition est donc
  **garantie**, là où l'ancien tirage pondéré (`tresor_a_risque`, supprimé) n'en
  donnait qu'une espérance biaisée. `issue` ∈ :
  - `tresor` — `or` versé au groupe (montant figé dans la carte) ;
  - `potion` — consommable rangé chez **le fouilleur** (`objet`) ;
  - `artefact` — arme **unique** du coffre désigné (`objet`, `coffre: true`) ;
  - `errant` — monstre du bestiaire instancié (`monstre`), **sans plafond**, sa carte revenant
    sous le paquet comme les autres. Carte 2024 (*Wandering Monster*) : il est posé sur une case
    **adjacente OU DIAGONALE** du fouilleur (les huit voisines, `caseLibreProche()`) et **frappe
    tout de suite** (`frappe_errant`, payload d'`attaque_monstre`) ; le fouilleur **continue son
    tour** (rien ne l'arrête). Si toutes les voisines sont occupées, il est posé « as close as
    possible » (repli, LR p. 15) et **ne frappe pas** : il joue au tour des monstres. **Décision de René
    (2026-10-16)** : le monstre errant est un monstre comme les autres pour la suite du round — s'il est
    ENCORE au contact du fouilleur à la phase des monstres du même round (le tour de Zargon), il frappe **à
    nouveau**, comme tout monstre. (Lecture du code : aucune exclusion de l'errant à cette phase ; pas encore
    vérifié en partie.) ⚠ **Défi du
    chevalier** : quand un Chevalier de la salle accepte la proposition, la frappe immédiate
    **attend sa réponse** — `defi_en_attente: true` sur le payload, et le monstre ne joue pas au
    tour des monstres tant que le défi est ouvert. Accepté : il frappe le Chevalier. Refusé,
    expiré ou impossible à placer : il frappe le fouilleur **à ce moment-là**, si celui-ci est
    toujours à son contact (`frappe` de la réponse `POST /reaction`, ou du `GET /etat` qui
    purge l'expiration), avec `apres_defi` sur l'`attaque_monstre` (`refuse` | `expire` |
    `impossible`). Le même chemin vaut pour une fouille de mobilier : aucune table de meuble ne
    rend aujourd'hui d'errant (`MobilierSeeder`), mais si l'une en rendait un, elle passerait
    par `appliquerButin()` et serait traitée pareil ;
  - `piege` — appliqué **tout de suite** au fouilleur (`declenchement`), jamais posé
    sur la grille. Deux cas, à ne pas confondre :
    - **carte « Hazard! » du paquet** (`variante: fleches | trou`, cartes 2021 et 2024) :
      **1 PV de Body exactement**, le tour s'arrête (`a_joue`), **ni jet ni poison**.
      Le payload `piege_declenche` porte `hazard: true`, `variante`, `piege.nom`
      (« Flèche cachée » / « Trou peu profond »), `degats` (ce qui a été réellement
      perdu) et `fin_de_tour: true` ;
    - piège **nommé** (un meuble : aiguille du tombeau, fiole de l'établi) ou
      « Piège de coffre » : effet du catalogue, d6 (1 PV ou Empoisonné) ;
    - **piège porteur d'un sort de Dread** (`effet.sort_dread` — « Piège de Boule de Flammes »,
      Spirit Queen's Torment, boîte `spirit_queen`) : le sort du CATALOGUE est lancé sur le fouilleur,
      au point de passage de tout sort de Dread (défenses, dés rouges, `MoteurDegats`). Le payload
      `piege_declenche` porte `sort_dread: {type: "sort_dread", sort, lanceur: {nom: "Le piège"},
      resultats: [...]}` — une victime, avec `degats`, `pv_body_apres`, `cible_tombee`, `des_rouges`
      et `degats_bruts`, ou `absorbe: true` ; `degats` reprend la perte RÉELLE, et `fin_de_tour: true`.
      Aucun `lanceur_id` : le Bâton Ancien ne renvoie rien à un piège, et ne le propose donc pas.
  - Une table de meuble (`effet.fouille`) ne retient, à chaque fouille, que les pièces admises par le
    thème du groupe : un piège (`pieges.boite`) ou un objet (`objets.boite`) d'une autre boîte n'y
    entre jamais, et les autres entrées gardent leur poids.

  - `rien`.

  Clés additionnelles du payload : `deck_restant` (cartes encore en pioche),
  `deck_vide` (deck épuisé → rétrogradé en `rien`), `coffre`, `sac_deborde`
  (l'objet a été remis **au-delà** de la capacité du sac — cf. ci-dessous),
  `objet_indisponible` (carte pointant un objet absent du catalogue).

  **Sly Storage** (FL-Q p. 7, First Light, 2026-09-30) : la salle a une
  **armoire** (`mobiliers` « Armoire », encore debout — ni détruite) et c'est
  le **premier** héros du groupe à y fouiller un trésor (`quetes.tresors_fouilles`
  encore vide pour cette salle, lu AVANT de l'y inscrire) → il tire **DEUX**
  cartes, résolues dans l'ordre. Le payload porte `armoire: true` sur la carte
  principale et `carte_armoire` (la seconde carte, de la **même forme** qu'un
  payload `fouille_tresor`, y compris son propre `declenchement` si elle est un
  piège). ⚠ La seconde carte **ne marque pas** une seconde entrée de
  `tresors_fouilles` — ce n'est pas une seconde fouille du héros, c'est le
  meuble qui en rend une de plus pour le même geste ; elle ne peut non plus
  **jamais** retomber sur le coffre désigné de la quête (déjà épuisé par la
  première lecture de `coffrePlein()`), toujours sur le deck ordinaire. ⚠ «
  Résolues dans l'ordre » n'admet aucune exception : la seconde se tire même si
  la première est un piège (qui ferme déjà le tour du héros) ou un monstre
  errant — rien dans le texte ne la conditionne à l'issue de la première.
  `JournalCombat`/`SceneDeTable` l'annoncent (ligne dédiée + scène « Armoire —
  seconde carte ») : un effet automatique que rien n'annonce est injouable.

  **Coffres et caisse : AU CONTACT, plus à la fouille de salle** (René,
  2026-10-02). « Fouiller — trésor » ne paie plus le coffre désigné ni la
  caisse : on les fouille par l'action **« Fouiller : Coffre »** /
  **« Fouiller : Caisse de ravitaillement »** (`type: fouille_mobilier`),
  offerte seulement quand le héros est adjacent au meuble.
  - **Tombeau** (*Return of the Witch Lord*, chantier 2026-10-23) : l'issue `monstre` fait sortir un
    mort-vivant de base, posé au contact ORTHOGONAL du fouilleur (repli sur la case libre la plus proche) ;
    payload `{issue: "monstre", monstre: {instance_id, nom, x, y}}`, annoncé « X sort du tombeau… ».
    Si rien ne peut sortir (créature hors bestiaire, aucune case libre) : `issue: "rien"` et
    `monstre_indisponible: true` — la fouille le dit au lieu de se taire.
  - **Coffre** dans une salle à coffre désigné (salle du fond, passages
    secrets) encore plein → la récompense du coffre de la quête (artefact,
    or ou potion de `carteCoffre()`) REMPLACE la table ordinaire du coffre ;
    payload `{type: "fouille_mobilier", mobilier: "Coffre", coffre_quete:
    true, issue, …}`. Une seule fois pour le groupe : `quetes.coffres_ouverts`
    (nouvel état durable, restauré par les snapshots). Depuis le 2026-11-07, le
    coffre est ensuite **vide** (`meuble_vide: true`, ci-dessous).
  - **Contenu fini** (René, 2026-11-07) : un meuble est un **sac de jetons**. Chaque
    entrée de sa table vaut `fois` jetons (1 par défaut ; 3 potions à la Table des
    brasseurs), chacun du poids de l'entrée ; la fouille en tire un, qui **sort du
    sac** — sauf « rien », remis dans le sac. Ce qui reste se partage la chance
    libérée. Le **Coffre** (`mobiliers.effet.un_seul_butin`) ne rend qu'**un**
    butin pour tout le groupe — de l'or, ou la récompense du coffre désigné ; un
    piège ne le vide pas et **rend sa fouille** au héros. Le meuble dont il ne
    reste que « rien » (ou le coffre qui a rendu son butin) est **vide** : le
    payload de la fouille qui le vide porte **`meuble_vide: true`**, le fil le dit
    (« Le trône est désormais vide »), et l'option **« Fouiller : X » n'est plus
    offerte à personne** — la manette n'a rien à déduire, le menu est la décision.
    Un meuble vide **mis en pièces** ne rend plus de `fouille_finale` (son payload
    s'arrête à `{detruit: true}`). État durable dans la grille :
    `grille.mobilier[i].tirees` (`{index d'entrée: compte}`) et `.fouille: true`
    (vide pour le groupe).
  - **Caisse de ravitaillement** (Against the Ogre Horde p. 5, boîte
    `horde_ogre`) → au PREMIER qui l'ouvre : `{issue: "caisse_ravitaillement",
    caisse_ravitaillement: true, objets: [{objet, sac_deborde?}, ×4]}`
    (4× Potion de guérison) ; aux suivants : `{issue: "rien", caisse_vide:
    true}`.
  - ⚠ Repli : une salle à coffre désigné SANS aucun coffre physique (pose
    refusée par le plancher de cases jouables) paie encore son coffre à la
    fouille de salle — sinon « atteindre et récupérer » serait impossible.

  Le monstre errant ne survient **que** par cette action (jamais par « Fouiller la zone »).
- **Coffre à artefact** : chaque quête désigne **une** salle — la plus profonde dans
  l'arbre des couloirs (`quetes.salle_artefact`) — abritant **au plus un** artefact de
  rareté `unique` (`quetes.artefact_objet_id`) : une **arme ou une armure**, jamais un
  consommable. Il **ne consomme aucune carte** du deck : c'est un bonus net, et le
  héros qui fouille le reçoit. Le tirage **écarte tout artefact qu'aucune classe
  ACTIVE du groupe ne pourrait porter** (croisement `tag_equipement` × maîtrises de
  classe × nœuds `acces_equipement`) — sinon l'unique artefact d'une quête pouvait
  être du butin mort. Plus aucun artefact disponible (tous déjà détenus, ou tous
  hors de portée du groupe) → le coffre verse `deck_fouille.or_coffre`. La salle-coffre n'est **jamais** exposée dans `EtatGroupe`
  (la table ne doit pas savoir où chercher).
- **Artefacts (rareté `unique`)** : **ni achat ni revente**. Ils n'apparaissent dans
  aucun profil de marchand, sont retirés de la liste vendable d'un panier, et une
  vente forcée est un **422** (« Un artefact ne se revend pas. »). La Forge les refuse
  également. Sac plein à la découverte : l'objet est remis **quand même**, en
  dépassement, avec `sac_deborde: true` — le refuser le perdrait à jamais ; le héros
  régularise en équipant la pièce (elle quitte le sac) ou en écoulant au marché.
  `/moi` expose désormais `equipement.capacite` / `equipement.occupation`, cette
  dernière pouvant dépasser la première.

## Montée de niveau (doc 01 §5 — par jalons)

Déclencheur : quête `sous_boss` ou `boss_final` **terminée** (victoire). Chaque
héros actif : **+1 niveau** ; à chaque niveau **pair**, +1 PV max (Body pour
barbare/nain, Mind pour elfe/magicien — départ playtest). Les **points de
compétence ne sont pas stockés** : `points_competence = (niveau − 1) −
Σ cout des nœuds non innés acquis` (dérivé, toujours juste ; le coût, 1 ou 2,
est exposé plus bas, §« Le pouvoir final et le `cout` »).

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| POST | /groupes/{identifiant}/competences | {personnage_id, competence_id} | acquiert une case de la grille (422 : pas son héros, classe différente, déjà acquise, prérequis manquant, **points insuffisants pour son `cout`** — la phrase même de `achats[].raison`) |
| GET | /api/moi | — | personnages enrichis : `niveau, points_competence, competences: [{id, nom, description, cout, rang, statut, libelle, raison, cadence}], achats: [{id, cout, achetable, raison}]` (voir ci-dessous ; `nom`/`description` ajoutés le 2026-10-10 : une entrée « Disponible » se lit seule ; `cout`, `rang` et `achats` le 2026-10-22) |
| GET | /api/competences | — | catalogue des grilles : `[{id, classe, nom, description, type, innee, categorie, categorie_icone, colonne, rang, cout, effet, avantage, avantage_icone, prerequis_id}]` |

**La GRILLE de talents** (René, 2026-08-23) — chaque classe a **3 colonnes ×
3 lignes**. La colonne est une **catégorie propre à la classe** (`categorie`,
libellé libre : « Furie » chez le barbare, « Traque » chez l'explorateur), et
acquérir la ligne *n* exige la ligne *n−1* **de la même colonne**. `prerequis_id`
porte toujours cette règle et ne change pas de sens : le seeder le **calcule**
depuis `(classe, colonne, rang − 1)` au lieu de le nommer, ce qui rend
impossible une chaîne traversant deux colonnes. Neuf cases pour 4 à 7 points de
campagne : on descend une colonne, on renonce à une autre. Depuis le 2026-10-22,
une colonne peut porter un **4e rang**, son pouvoir final (section suivante).

**Le pouvoir final et le `cout`** (René, 2026-10-22 — `docs/regles/talents-et-capacites.md`,
« Pouvoirs finaux ») : une colonne peut porter un **4e rang** qui coûte **2 points** et
exige le rang 3 de la même colonne. Les rangs 1 à 3 coûtent **1**. Une colonne sans 4e
rang reste valide. Le coût est une donnée, `competences.cout`, publiée partout où un
nœud l'est — `GET /api/competences`, `GET /api/guide`, `GET /api/moi` (`competences[]`) ;
une capacité de carte (`innee`) publie `cout: 0`, elle ne coûte rien. Les points deviennent
`points_competence = (niveau − 1) − Σ cout des nœuds non innés acquis`
(`Personnage::pointsCompetence()`, la seule formule ; `pointsDepenses()` en donne la somme).

⚠ **La décision d'achat est publiée, jamais recalculée.** `GET /api/moi` porte, pour chaque
héros, `achats: [{id, cout, achetable, raison}]` : une entrée par case de la grille de SA
classe (les capacités de carte n'y figurent pas). `achetable` vaut `true` quand le prérequis
est acquis ET que `cout ≤ points_competence`. Sinon `raison` nomme la règle qui ferme la case :
« Prérequis : {nom du nœud du dessus} » ou « Coûte {cout} point(s) de compétence : il t'en
reste {points} ». `raison` vaut `null` pour une case achetable et pour une case déjà acquise
(celle-ci se lit dans `competences[]`). `POST /groupes/{identifiant}/competences` refuse selon
**la même décision** (`App\Partie\Talents::achats()`, un seul point de passage) : le 422 porte
la phrase que la case affiche grisée. La manette ne recalcule ni le prérequis ni le solde.

⚠ **Seul ce qu'on ACHÈTE compte.** Une capacité de carte ne coûte rien et n'entre ni dans
`points_competence` ni dans `achats`. Le score de puissance du groupe (`ScorePuissance`) ajoute
+1 par point dépensé : un pouvoir final vaut donc +2 au budget de rencontre du héros qui l'a
acheté.

Les **capacités de carte** (`innee: true`) sont **hors grille** — `categorie`,
`colonne`, `rang` et `prerequis_id` à `null` : elles viennent avec la figurine
et ne coûtent aucun point.

⚠ **Deux textes par nœud, et les deux sont affichés.** `description` est la
phrase de jeu, écrite à la main (le gain, sa condition, sa cadence) ;
**`avantage` est DÉRIVÉ de `effet`** par `App\Engine\MotsClesTalent` et n'est
jamais saisi — c'est ce qui garantit qu'un talent ne promette pas autre chose
que ce qu'il fait. `avantage_icone` est son icône Material Symbols. Le front
n'a donc plus de table de correspondance à tenir : la sienne était keyée sur des
noms de *colonnes* du personnage et ne produisait **jamais** la moindre puce
d'effet pour une compétence.

⚠ **`/moi.competences` publie la DÉCISION d'usage, pas ses ingrédients**
(René, 2026-09-14 : « afficher si une abileté est disponible ou non et pourquoi
il n'est pas disponible quand c'est le cas »). Chaque entrée acquise —
nœud de grille **et** capacité de carte — vaut
`{id, statut, libelle, raison, cadence}` :

- `statut` ∈ **`permanent`** (passif toujours actif, aucune fenêtre),
  **`disponible`**, **`indisponible`** — c'est lui qui porte le style ;
- `libelle` est le texte du statut (« Toujours actif », « Disponible »,
  « Indisponible ») : le vocabulaire d'affichage vit côté serveur ;
- `raison` n'est renseignée **que** sur `indisponible`, et nomme la règle qui
  ferme la capacité — « Déjà utilisée cette quête », « Déjà utilisée ce tour »,
  « Utilisable en quête seulement », « Exige 5 PV de Body ou moins (tu en
  as 8) », « Exige un bouclier équipé » ;
- `cadence` est la fenêtre lisible (`une fois par quête`/`tour`/`attaque`),
  `null` pour un passif permanent.

La source est **`App\Partie\Talents::fiche()`**, le même point de passage que
`Talents::disponible()` — le booléen du moteur et la phrase du joueur sortent
d'une seule évaluation, et ne peuvent donc pas se contredire. ⚠ La condition
« **requires shield** » y est entrée à cette occasion : elle vivait dans un
`MoteurReactions::bouclierSiRequis()` privé, empilé **après** `disponible()`,
si bien que le moteur refusait *Inébranlable* sans bouclier pendant que toute
autre lecture la croyait ouverte.

⚠ **Les talents se lisent par MÉCANIQUE, jamais par nom de nœud.**
`effet.mecanique` appartient au vocabulaire fermé `MotsClesTalent::MECANIQUES`,
où chaque entrée déclare son lecteur moteur. Le câblage par nom laissait une
quinzaine de nœuds des classes d'extension parfaitement muets (*Esquive*,
*Garde haute*, *Prestance*, *Coup sauvage*, *Second couplet*, *Communion*…).

**Création d'un personnage** (`POST /api/personnages`) — `{nom, classe,
elements?, sorts_elfiques?}`. `elements` vaut pour les lanceurs à écoles
(Magicien 3, Elfe 1) ; **`sorts_elfiques` (3 identifiants) est la seconde voie de
l'Elfe**, exclusive de `elements` (422 si les deux, 422 pour toute autre classe,
422 si un identifiant n'est pas du répertoire `elfique`). Ne rien envoyer reste
permis et vaut l'école par défaut. Le catalogue du répertoire se lit dans
`GET /api/guide` (`sorts[]`, filtrés sur `element === 'elfique'`, `id` inclus).

**Suppression d'un personnage CRÉÉ PAR ERREUR** (`DELETE /api/personnages/{id}`,
René 2026-09-18 : « on n'est pas en mesure de supprimer un personnage créé en
erreur »). Rien ne le permettait : le roster ne savait qu'ajouter.

⚠ **Trois conditions, toutes vérifiées serveur**, et la troisième est le cœur du
garde-fou :
1. le personnage appartient au **joueur authentifié** (404 sinon — on ne dit pas
   à un joueur que le héros d'un autre existe) ;
2. il est **`disponible`**, c'est-à-dire `groupe_actif_id === null`. On réutilise
   la décision **déjà publiée** par `/moi` plutôt que d'en réinventer une : un
   héros engagé se retire de son groupe d'abord ;
3. il **n'a JAMAIS JOUÉ** — aucune ligne dans `etat_personnage_quete` (jamais
   entré en quête) **ni** dans `personnage_historique` (jamais fini de
   campagne). 422 nommé sinon.

⚠ **Le vétéran est délibérément EXCLU, et c'est un choix écrit** (René,
2026-09-18). Un héros entre deux campagnes porte des niveaux, de l'or, un
équipement et un historique : c'est de la **donnée de campagne**, que la règle
dure du projet interdit de détruire. Ce point d'entrée ne couvre que l'erreur de
saisie — un roster qui se range (archiver un vétéran) est un **autre** chantier,
nommé ici pour ne pas être confondu avec un oubli.

Suppression **atomique**, en une transaction : inventaire, compétences, sorts,
conditions et appartenance de groupe partent avec la ligne. ⚠ Un `DELETE` nu
laisserait ces lignes orphelines — c'est la leçon de `ClotureCampagne::purger()`,
qui existe précisément parce qu'effacer un groupe sans ses annexes en laissait
partout. Réponse `204`.

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| DELETE | /personnages/{id} | — | supprime un personnage **jamais joué** du roster ; 404 : pas le sien ; 422 : engagé dans un groupe, ou a déjà joué |
| PUT | /groupes/{identifiant}/sorts-elfiques | {personnage_id, sorts: [3]} | **rechoix** des 3 sorts elfiques — **hub uniquement**. 422 : en quête, héros d'un autre joueur, classe ≠ elfe, sorts hors répertoire, ou **Elfe parti sur une école** (ce choix-là est définitif) |
| PUT | /groupes/{identifiant}/sorts-repertoire | {personnage_id, element_actuel, nouveau_repertoire} | **remplace** un élément CONNU par une AUTRE école à laquelle le héros a droit — **sans limite d'école depuis le 2026-11-06** (René : « Ne limitons pas les écoles de magie et ce en tout temps, on n'est pas limité aux jeux de cartes disponibles ») : la liste d'*Arcane Library* (`MoteurSorts::repertoiresSupplementaires()`), soit `protection`/`detection`/`tenebres` pour les cinq classes de lanceurs, plus les écoles élémentaires (`feu`/`eau`/`terre`/`air`) qu'il ne connaît pas pour le Magicien et l'Elfe ; dans toute campagne, quelles que soient ses boîtes, et sans partage entre héros. Jusque-là : les trois optionnels seulement. **Hub uniquement.** 422 : hors hub, héros d'un autre joueur, non-lanceur, `element_actuel` non connu de ce héros, `element_actuel` = `parchemin` (ce n'est pas un répertoire), `nouveau_repertoire` **déjà connu de ce héros** (le refuser évite de perdre un répertoire en silence) ou hors de ce à quoi il a droit. Les répertoires offerts et remplaçables sont publiés par `/moi` (`repertoires`). Rejouable entre deux quêtes (« Spellcasters may change their spells between quests ») — y compris d'un répertoire optionnel à un autre |

À l'acquisition, les effets **passifs chiffrés** du nœud (`effet` JSON :
`attribut_body/attribut_mind/des_attaque/des_defense/pv_body_max/pv_mind_max/
deplacement_base/bonus_sac` +n) sont appliqués au personnage ; les nœuds
`actif`/`deblocage` sont seulement enregistrés (résolution ultérieure). *Œil du
mineur* (Nain) est lu par le moteur de pièges dès acquisition.

⚠ Un passif portant une **`condition`** (Frénésie « sous la moitié des PV »,
Garde tenace « à la première attaque du combat ») n'est **pas** un bonus
permanent : il n'entre dans aucune colonne et se résout en situation — l'y
mettre le ferait valoir tout le temps. La règle est unique
(`Competence::estBonusPermanent()`). Et les deux colonnes de dés
(`des_attaque`, `des_defense`) appartiennent à `Equipement::recalculerCombat()`,
qui les **reconstruit** depuis toutes leurs sources — classe + nœuds permanents
+ équipement + Forge — à chaque changement d'équipement : elles ne reçoivent
donc jamais de delta à l'acquisition, sous peine d'être comptées deux fois.

Broadcast canal `groupe.{identifiant}` : `.niveau.monte`
({personnages: [{id, nom, niveau, points_competence, gains: [...]}]}) émis à la
clôture victorieuse d'une quête à jalon, avant `.groupe.etat`.

## Équipement (doc 01 §7 — au hub uniquement)

Ferme la boucle économique : marché → sac → **équiper** → plus fort en quête.
**AU HUB** seulement (422 en quête au MVP). Les effets chiffrés de l'objet
(`des_attaque`/`des_defense`) s'appliquent aux **colonnes** du héros à
l'équipement et sont révoqués au déséquipement — même patron que les nœuds de
compétence, donc combat, fiche et budget de rencontre lisent l'équipement sans
calcul « effectif » séparé.

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| POST | /groupes/{identifiant}/equipement | {personnage_id, inventaire_id, emplacement?} | équipe une pièce du **sac** ; auto-swap de l'occupant vers le sac ; 422 : pas au hub, pas son héros, objet non montable, main occupée (voir ci-dessous), **maîtrise manquante** (`objets.tag_equipement` absent des tags de la classe et de ses nœuds), ou **emplacement tenu par une pièce inamovible** (`retirable: false` sur `/moi`, 2026-10-29 : « porté pour toujours », rien ne le remplace) |
| DELETE | /groupes/{identifiant}/equipement | {personnage_id, inventaire_id} | déséquipe (retour au sac, dés révoqués) ; 422 : pas au hub, objet non équipé, **sac plein**, ou **pièce inamovible** (`retirable: false`, 2026-10-29 : une malédiction portée ne se range pas — `Equipement::retirable()`, le même prédicat que le menu) |
| POST | /groupes/{identifiant}/dons | {personnage_id, inventaire_id, vers_personnage_id, quantite?} | **donne** un objet à un autre héros actif du groupe ; 422 : pas au hub, `personnage_id` pas son héros, `vers_personnage_id` hors du groupe ou = donneur, objet **équipé** (à déséquiper d'abord), `quantite` > pile, ou **sac du receveur plein** |

Réponse (POST/DELETE) : `{personnage: {id, des_attaque, des_defense}}` (dés à
jour, équipement inclus). La source complète reste `GET /moi` — le front
re-`GET /moi` après chaque manip pour rafraîchir fiche + sac. Slots :
`arme_principale`, `arme_secondaire` (bouclier), `armure`. Journal `systeme` :
`equipement_equipe` / `equipement_retire`.

**Les parchemins au sac — `parchemins[]` (2026-11-06).** Chaque personnage de `GET /moi` publie `parchemins: [{inventaire_id, nom, quantite, avantages, charges, lecture}]` — les lignes d'inventaire de catégorie `parchemin`. Ni rangées au sac (`emplacement: consommable`) ni potions, elles ne paraissaient nulle part hors du menu d'action, au moment de les lire (« le nain a gagné un parchemin mais il ne le voit pas dans son sac », partie réelle). `lecture` est la phrase DÉCIDÉE par le serveur : où il se lit (« Actions → « Lire un parchemin » », ou « juste après un jet » pour *Vision du futur*) et, pour un héros qui ne lance pas de sorts, son jet de Mind (« 2 crânes sur 2 dés, perdu si raté ») — la difficulté vient de `MoteurSorts::difficulteLecture()`, le point de passage que le résolveur lit aussi. Le sac l'affiche avec son ⓘ et, au hub, « Donner » comme une potion.

**Les deux mains** (dual-wielding, 2026-08-12). `emplacement` n'a de sens que
pour une arme à **une** main, qui va en `arme_principale` **ou** en
`arme_secondaire` ; omis, c'est l'emplacement naturel de la pièce. `/moi` expose
`equipement.sac[].slots` — un seul pour toute pièce ordinaire, **deux** pour une
arme à une main —, ce qui permet à la manette d'afficher « Main droite » / « Main
gauche » plutôt qu'un « Équiper » aveugle ; et `equipement.armes[]` porte
`emplacement`, `bouclier`, `deux_mains` et les `des_attaque` **de cette arme**
(la colonne du héros ne connaît que la main droite).

Quatre tenues sont légales, et quatre seulement : deux armes à une main · une
arme à deux mains · une arme à une main + un bouclier · une arme à une main
seule. Une arme à deux mains prend donc les deux : rejet explicite (jamais
d'auto-déséquipement croisé), c'est au joueur de choisir ce qu'il pose. ⚠ La
seconde arme **n'apporte aucun dé** — elle apporte une option d'attaque de plus
(voir §Ciblage en deux temps). En quête, l'action d'équipement se dédouble de la
même façon : `equiper_{id}` (main droite) et `equiper_{id}_gauche`.

### Gérer son inventaire EN QUÊTE — trois gestes, deux créneaux

Doc 01 §7 nomme trois gestes d'inventaire. Tous passent par `POST /choix`,
**jamais** par les routes REST ci-dessus, qui restent **hub-only** : manipuler
son sac en quête est un geste **de tour**, pris dans l'ordre d'initiative, pas un
appel hors-tour.

⚠ **ÉCART ASSUMÉ AVEC LE CANON, et il faut le lire comme tel** (René,
2026-09-17). Doc 01 §7 écrit « Gérer son stuff coûte **l'action du tour** » et
range les trois gestes sous cette phrase. **`jeter` en sort** : il ne coûte rien
et se répète. La raison est une tension que le canon crée lui-même au paragraphe
juste au-dessus — « sac plein → il faut **jeter un objet** pour le prendre
(tension de gestion) » : au prix d'une action par pièce, se délester devant un
coffre coûtait le tour entier, et la tension devenait une punition. Les deux
autres gestes restent au prix fort. Ce n'est pas une omission ni une simplification
d'implémentation : c'est une règle maison, écrite ici et dans
`docs/regles/equipement-et-armurerie.md`.

| Geste | Option | Porte | Créneau |
|---|---|---|---|
| Équiper / ranger | `equiper_{id}` · `equiper_{id}_gauche` · `desequiper_{id}` | une pièce par option | action |
| **Échanger avec un allié adjacent** | `echanger` | `parametres.allies[]` | **action** (la séance entière) |
| **Jeter un objet du sac** | `jeter` | `parametres.objets[]` | **interaction — GRATUIT** |

⚠ **Les deux nouvelles suivent « une action, puis un sous-choix »** (§Ciblage en
deux temps) : l'option ne porte pas un objet, elle porte **la liste** des objets.
Un sac de six pièces aurait sinon ajouté douze boutons au menu d'action, que le
doc 13 §3.1 borne à « 2 à 5 options claires ».

**`jeter` — GRATUIT** (créneau `interaction`, René 2026-09-17 : « jeter des items
ne prend pas d'action, permettant de jeter plusieurs choses dans le même tour »).
Chaque entrée de `objets[]` porte `cle` (`"objet:{id}"`), `inventaire_id`, `nom`
et `quantite`. ⚠ **L'option est émise HORS de la garde `! $aAgi`** : gratuite
mais masquée dès que le héros a agi, elle le serait pour rien — or c'est
justement après avoir agi qu'on veut se délester. ⚠ La leçon d'`actionner_levier`
(retiré des gratuits le 2026-08-24 : un jet retentable sans coût se relance à
l'infini) **ne s'applique pas** — chaque jet **retire** une pièce, la suite est
finie et décroissante ; la répétition est le but, pas la faille.

⚠ **L'objet est DÉTRUIT**, il ne tombe pas au sol : le moteur n'a aucune couche
d'objets posés, et en inventer une serait une mécanique entière. Précédent de
l'arme lancée (`consommerArmeLancee()` **supprime** la pièce). La manette
confirme avant d'envoyer — seul geste du jeu qui détruit de la valeur sans rien
rendre. → arbitrage `docs/regles/equipement-et-armurerie.md`

**Quantité.** Quand `quantite > 1`, un palier de saisie numérique s'ouvre (`min`
1, `max` = la pile). Corps : `{option_id: "jeter", parametres: {cle, quantite}}`.
⚠ Le `max` publié est **re-validé** à la résolution contre la ligne en base : un
champ numérique est la plus facile des whitelists à contourner. Une `quantite`
absente vaut 1.

**`echanger` — la SÉANCE du canon**, doc 01 §7 : « transférer armes/armures
**entre les deux inventaires**, dans la limite des **capacités respectives** ».
Bidirectionnel et multiple, pour **une** action. L'option porte
`parametres.allies[]`, un par héros **orthogonalement adjacent** (Manhattan = 1)
et **debout** ; chaque entrée porte `cle` (`"heros:{id}"`), `nom`, les deux sacs
(`mon_sac[]`, `son_sac[]` — par ligne : `inventaire_id`, `nom`, `quantite`,
`encombrant`) et les deux capacités (`ma_capacite`, `sa_capacite` :
`{occupation, max}`).

Corps : `{option_id: "echanger", parametres: {cle, transferts: [{inventaire_id,
vers_personnage_id, quantite}]}}`. ⚠ **La capacité se juge sur l'ÉTAT FINAL**, et
c'est la raison d'être de la séance : deux sacs pleins qui **échangent** deux
armures est légal au canon, alors qu'aucun ordre d'application ne passerait un
contrôle pièce par pièce. Le serveur calcule, pour chacun des deux héros,
`final = occupation − encombrants sortants + encombrants entrants`, refuse en 422
**en nommant le sac qui déborde**, et n'applique rien — la séance est atomique,
une seule transaction.

⚠ **Le seuil n'est PAS `final ≤ capacité`, mais `final ≤ capacité` OU
`final ≤ occupation de départ`.** Un sac peut être **légitimement en
dépassement** — « un butin de quête passe outre la capacité », dit
`DonObjet`, « et donner est justement la façon de régulariser ». Avec le seuil
naïf, le héros au sac débordant serait le seul à ne **jamais** pouvoir s'en
servir pour se délester : refusé pour un état qu'il vient précisément
d'améliorer. La règle exacte est donc « on ne finit pas au-dessus de la
capacité, **ou** on ne s'est pas aggravé ». Le receveur ordinaire reste vérifié
strictement, puisque recevoir augmente son occupation.

⚠ **Chaque `inventaire_id` est re-validé** comme appartenant à l'un des deux
héros, non **équipé**, et `vers_personnage_id` comme étant l'autre : la liste
publiée est la whitelist, et un transfert est un triplet qu'un client peut
inventer entièrement.

⚠ **Aucun accord n'est demandé à l'allié** — le canon dit « échanger avec un
joueur adjacent » et la table le fait de vive voix. Choix assumé : on peut vider
le sac d'un allié sans le lui demander.

⚠ **`encombrant` est publié PAR PIÈCE** pour que la séance affiche un total qui
bouge en direct sans re-dériver de règle serveur : le client **additionne des
entiers**, il ne juge jamais « un consommable ne compte pas ». L'aperçu peut se
tromper ; le refus du serveur fait foi.

Règles communes : une pièce **équipée** ne part pas (la ranger d'abord — ses dés
doivent être révoqués proprement) ; l'option n'est **pas émise** sans entrée
jouable (`echanger` sans allié adjacent, `jeter` sur un sac vide).

⚠ Les deux gestes sont **annoncés** : journal `action` **et** ligne dans
`.combat.journal`. Le fil de combat était muet sur `equiper`/`desequiper`, qui
retombaient sur son `default` — corrigé en même temps, même règle.

`achats[].personnage_id` est accepté mais **jamais envoyé par la manette**, qui
n'expose aucun sélecteur de destinataire : **chacun achète pour soi**, et corrige
après coup par un don au hub (`POST /dons`) si la pièce échoit au mauvais héros.
Le défaut est donc le premier héros du joueur. Ce n'est pas une fonctionnalité
inachevée mais un choix de flux.

L'étal (`EtatMarche.inventaire[]`) porte `tag_equipement` par pièce, et `/moi`
expose `equipement.maitrises` (les tags du héros) — rendus par **le service qui
fait aussi le contrôle**, pour qu'un badge ne puisse pas annoncer autre chose que
ce que le moteur appliquera. La manette en déduit un badge **« Non maîtrisé »**,
purement informatif : **l'achat n'est jamais bloqué**, puisque la bourse est
commune et que le don entre héros existe — acheter une pièce pour un coéquipier
est légitime. `maitrises` absent (ancien client) → aucun badge, plutôt qu'un badge
faux sur tout l'étal.

**Emplacements équipés** : cinq (`App\Partie\Equipement::SLOTS`) —
`arme_principale`, `arme_secondaire` (bouclier), `casque`, `armure`, `talisman`.
Casque, armure de corps et bouclier se **cumulent** jusqu'aux 6 dés de défense du
plateau (LR p. 7) ; le talisman porte les bijoux d'artefact, qui relèvent les PV
maximum au lieu de donner des dés.

**Maîtrises d'équipement** (doc 01 §7) : chaque arme/armure porte un
`tag_equipement`, chaque classe un `tags_equipement` de base
(`classes_heros`), et les nœuds `{mecanique: acces_equipement, tags: […]}` en
ajoutent. Les tags traduisent, une pour une, les restrictions de classe écrites
sur les cartes (`reference/16_armurerie.md` §2.2) : barbare/nain/elfe prennent
tout sauf le lourd (nœud *Maîtrise lourde*) ; le **magicien** est limité aux
armes légères et d'érudit, et ne porte aucune armure ordinaire — ses nœuds *Cuir
d'apprenti* et *Escrime de fortune* levant chaque limite —, mais il est le
**seul** à pouvoir porter brassards et cape (`armure_magicien`). Quatre tags
`talisman_*` réservent de même un bijou d'artefact à chaque classe.
`deux_mains` reste **orthogonal** au tag (il interdit le bouclier, rien d'autre). Le message d'erreur **nomme le nœud** à prendre quand il en existe
un dans l'arbre de la classe, et dit « hors de portée » sinon. Classe sans tags
déclarés → **aucune restriction** (échec ouvert). La vérification n'a lieu qu'à
l'équipement : une pièce déjà portée n'est jamais retirée rétroactivement.

### La Forge du Nain devient ATTEIGNABLE (2026-09-18)

`GET /api/forge` et `POST /api/groupes/{identifiant}/forge` existaient, testés et
verts, **depuis des mois — et aucun écran ne les appelait**. Le seul « forge »
de `resources/js` était le verbe, dans une phrase de l'écran narrateur. Une
règle du canon (doc 01 §Forge) entièrement implémentée et **injouable** : ni
clé décorative ni lecteur manquant cette fois, mais l'écran.

⚠ **Et les améliorations déjà posées n'étaient publiées nulle part** : un objet
forgé ne se distinguait d'un objet ordinaire sur aucun écran. Le projet
protégeait pourtant soigneusement cette donnée — la séance d'échange déplace la
ligne d'inventaire plutôt que de la recréer *précisément* pour ne pas perdre les
`ameliorations`, et un test l'épingle — alors que personne ne pouvait en créer
une seule en jouant.

`/moi` porte désormais, sur chaque ligne d'inventaire arme/armure (portée **et**
au sac) :

| Champ | Contenu | Pourquoi côté serveur |
|---|---|---|
| `ameliorations` | `[{nom, avantages}]`, traduites par `MotsClesEquipement::avantages()` | un **fait sur l'objet**, visible par tous — même un joueur sans nain voit qu'une pièce est forgée |
| `forgeable` | la **DÉCISION** : ce joueur peut-il forger CETTE pièce MAINTENANT | hub, forgeron actif lui appartenant, rareté ≠ `unique`, pas déjà améliorée — quatre ingrédients qu'un client recombinerait de travers |
| `forge_catalogue` | `[{id, nom, prix, avantages}]` | **la liste blanche exacte** que `POST /forge` acceptera, même filtre `Forge::ameliorationsApplicables()` |
| `charges` (2026-09-25) | `{restantes, max}` pour un objet à charges, `null` sinon ; et la ligne de charges d'`avantages` dit « 2 utilisations restantes sur 4 » | le restant de **CET exemplaire** (`MoteurCharges::restantes()`, `null` en base = neuf). Le sac affichait le chiffre du CATALOGUE — l'arc de Sylvan disait « 4 » avec 2 flèches. Le résultat d'une action porte `charges_depensees: [{objet, personnage, restantes, max, detruit}]` (une entrée par exemplaire, `App\Partie\TamponCharges` rempli par `MoteurCharges`), et le fil en fait « Orbe Céleste de Lyra : 2 utilisations restantes sur 4 » ou « … est épuisé et se brise » — la destruction n'existait jusque-là que dans l'historique, jamais à la table. ⚠ **Charges ≠ fenêtre** (René) : seul un total `effet.charges` se dépense et se brise ; un objet `frequence` (« une fois par quête ») se réarme à chaque quête, ne se brise jamais et n'apparaît ni ici ni dans le badge |

⚠ `App\Partie\Forge` est le **point de passage unique** entre le 422 réel
d'`appliquer()` et la décision publiée : un test les confronte **dans les deux
sens**, parce qu'un bouton offert sur une pièce refusée est le même défaut qu'un
bouton manquant sur une pièce forgeable.

⚠ **Le prix n'entre PAS dans `forgeable`**, et c'est délibéré : l'or commun bouge
à chaque tick, et par amélioration choisie. Le front grise une option trop chère
en comparant deux nombres **déjà publiés** (`EtatGroupe.or` et le `prix` de
l'entrée) — une arithmétique, pas une règle re-dérivée ; exactement ce que
`RecrutementHub` fait déjà pour les mercenaires.

⚠ `POST /forge` diffuse `EtatGroupeDiffuse` comme `/dons` et `/mercenaires` :
sans cela, ni la bourse commune ni la pièce forgée d'un compagnon ne se
mettaient à jour en direct sur son propre écran.

⚠ **Non couvert, et nommé** : l'API autorise le Nain à forger l'équipement d'un
**autre** héros, mais aucun écran ne le propose — `SacTab` ne montre que le sac
du joueur connecté. L'affichage de l'amélioration posée, lui, est bien visible
dans ce cas. Un sélecteur de compagnon reste à faire.

**Don d'objets** (`POST /dons`) — répartition du butin au hub. Autorisation
**asymétrique** : on donne depuis SES héros, vers **n'importe quel héros actif**
du groupe (même logique que la Forge, où le Nain travaille l'équipement de ses
compagnons). Le receveur ne confirme rien, mais sa capacité de sac est vérifiée ;
le **donneur** peut être en dépassement — se délester est justement la façon de
régulariser un sac saturé par un butin de quête. Les consommables se transfèrent
par pile et **fusionnent** chez le receveur ; tout le reste **change de
propriétaire sans changer de ligne d'inventaire**, ce qui préserve les
améliorations de Forge de l'exemplaire. Un artefact `unique` circule aussi : il
appartient au groupe, et donner n'est pas vendre. Réponse :
`{don: {objet, quantite, vers: {personnage_id, nom}}}` ; journal `systeme`
`objet_donne` ; broadcast `.groupe.etat` (la manette du receveur re-`GET /moi`).

### Forge gratuite — Chef-d'œuvre du Nain (pouvoir final, lot B, 2026-10-23)

Le nœud **Chef-d'œuvre** (nain·Forge, 4e rang, `cout: 2`, mécanique `forge_gratuite`)
rend **une** amélioration gratuite **à chaque passage au hub**. Un passage = la phase de
hub qui suit une quête **achevée** (terminée ou échouée) ; le hub d'avant la première
quête n'en est pas un. La marque « déjà utilisée à ce passage » vit en base, sur le
**héros** (`personnages.chef_oeuvre_quete_id`, l'id de la quête qui a fermé le passage) :
la décision est `App\Partie\Forge::gratuiteOuverte()`, la seule lecture.

- `/moi` publie, **par amélioration** de `forge_catalogue[]` : `prix` vaut **0** et
  `gratuite: true` tant que l'amélioration est ouverte pour le forgeron du groupe.
  Une pièce non forgeable n'a pas de prix à publier, donc pas de gratuité. Le
  `forgeable` ne change pas : le prix n'y entre toujours pas.
- `POST /groupes/{id}/forge` : si le forgeron a l'amélioration ouverte, **aucun débit**
  et aucun contrôle de bourse ; la marque est posée dans la même transaction.
  La réponse porte `gratuite: true|false` (201) ; le journal `systeme`
  `forge_appliquee` porte le même `gratuite`. Pas de 422 pour cela : le serveur décide,
  et une seconde amélioration au même passage est payée au prix du catalogue.
- Le fil ne publie pas de ligne de hub pour la gratuité : le prix affiché à `0`
  (« gratuit » côté manette, `opt.gratuite`) est l'annonce.

### Pouvoirs finaux, lot B — options et payloads (2026-10-23)

Cinq nœuds de la grille (`CompetenceSeeder`), chacun avec son lecteur déclaré dans
`MotsClesTalent` :

| Nœud (colonne) | Mécanique | Option (`id` / `type`) | `creneau` | Payload |
|---|---|---|---|---|
| Tunnelier (nain·Mine) | `tunnelier` | `tunnelier` / `tunnelier` | `action` | `type: "tunnelier"` |
| Mémoire parfaite (magicien·Érudition) | `recuperer_sort_epuise` + `cout: geste_libre` | `memoire_parfaite` / `memoire_parfaite` (`parametres.sorts[]`) | `interaction` | `type: "concentration"`, `geste_libre: true`, **sans** `tour_sacrifie` |
| Chef-d'œuvre (nain·Forge) | `forge_gratuite` | (aucune option : `/moi` et `POST /forge`) | — | `gratuite` |
| Flair du pisteur (explorateur·Traque) | `refaire_fouille_negative` | (passif) | — | annonce `talents_declenches` |
| Trésor caché (explorateur·Butin) | `fouille_meilleure_carte` | `fouiller_tresor_cache` / `fouille_tresor_cache` | `action` | `type: "fouille_tresor"`, `tresor_cache: true` |

- **Tunnelier** : le héros reçoit, pour CE tour, l'effet **exact** du sort Traverser la
  Pierre — le même buff `franchit_mur`, de durée `ce_tour`, de source
  `sort:Traverser la Pierre` (`MoteurSorts::appliquerTunnelier()`). Il paie le coût du
  sort : **l'action** (`a_agi`). Une fois par quête (`capacites_utilisees`). La traversée,
  le brouillard (`casesInconnues()`) et la chute dans la roche (`verifierRocheMortelle()`)
  sont ceux du sort. Aucune limite d'épaisseur de mur. Le menu ne l'offre pas si le sort
  est absent du catalogue.
- **Mémoire parfaite** : récupère un sort épuisé comme « Se concentrer », sans marquer
  `a_joue` ni `a_agi`. Sa fenêtre est la sienne (`cout: geste_libre`) : elle ne consomme
  pas celle de Concentration (`cout: tour_complet`), et réciproquement. Le fil dit « d'un
  geste libre — sans perdre son tour ni son action ».
- **Flair du pisteur** : une fouille de salle OU de meuble dont la carte (ou la ligne de
  table) est **négative** — `rien`, `piege`, `errant`, ou un objet absent du catalogue —
  est refaite une fois : la première carte est écartée (son effet ne se joue pas), la
  seconde est gardée quelle qu'elle soit. Sans limite de nombre. Annoncé dans
  `talents_declenches` : « la fouille est refaite (piège écarté) ». Le Sixième sens
  s'applique d'abord, au tirage, puis le Flair juge la carte qui reste.
- **Trésor caché** : même créneau et même entrée `Quete::aFouille()` que « Fouiller —
  trésor ». Deux cartes tirées, la meilleure gardée selon l'ordre fixe
  `DeckFouille::ORDRE_TRESOR_CACHE` (artefact > potion > trésor par valeur en or > objet >
  rien > piège > errant), à égalité la première tirée. L'autre carte retourne sous le
  paquet quand le paquet l'a retirée (une carte REMISE y est déjà). Si la carte gardée est
  négative et que le Flair est là, elle est refaite une fois. Le payload porte
  `tresor_cache: true` ; le fil dit « tire deux cartes et garde la meilleure ». Dans une
  salle qui livre son **coffre désigné**, le coffre remplace le tirage : le pouvoir n'est
  ni dépensé ni appliqué, et le payload porte `tresor_cache_sans_effet: true`.

Le type `memoire_parfaite` n'est jamais journalisé : c'est une option de menu, et son
résultat est le payload `concentration`. `JournalCombat::TYPES` le déclare muet pour
cette raison.

## Sorts des héros (doc 02 — tout par les menus)

**Connaissance par éléments** (connaître un élément = ses 3 sorts, pivot
`personnage_sorts.disponible`) — parité HeroQuest de base à la création : le
**Magicien** choisit **3 éléments** (9 sorts ; `POST joueurs`/`POST personnages`
acceptent `elements: ["feu","eau","terre"]` — défaut feu+eau+terre), l'**Elfe**
**1 élément** (3 sorts ; défaut eau). La taille de `elements` est validée selon
la classe (Magicien 3, Elfe 1, autres 0). Barbare/Nain : parchemins seulement.
Éléments SUPPLÉMENTAIRES via l'arbre (même mécanique `element` sur
`POST competences`) : *Écoles* (répétable) du Magicien, *Première magie* /
*Second élément* de l'Elfe.

**Récupération (S5/S6)** : chaque sort est lançable **1×/quête** ; tout
redevient disponible au démarrage d'une quête ; aucun repos en cours de quête.
*Concentration* (nœud Magicien) : option de menu « Se concentrer » si le nœud
est acquis, qu'un sort est épuisé et qu'elle n'a pas servi cette quête —
sacrifie le tour, récupère UN sort au choix (`parametres: {sort_id}`).

**Résolution (moteur, jamais l'IA)** — options de menu `type: "sort"`
(`parametres: {sort_id, cible?}`) proposées au héros en quête :
- `degats` (Boule de Feu 2 dés, Trait de Feu 1 dé, Génie 4 dés — départ
  playtest) : dés de combat vs défense de la cible (règles de combat de base) ;
  **cible unique (2026-10-09)** : un sort de dégâts ne liste que des monstres
  (`cible: monstre`, comme sa carte) ; le tir ami ne subsiste que
  pour les sorts de **zone** (Flamme hypnotique, sans liste) et de **rayon** (Éclair,
  choisi par direction).
- `mental` (Sommeil, Tempête) : jet de Mind de la cible, binaire (S2), Mind 0
  immunisé ; effet = condition (`endormi` : hors combat jusqu'à attaque ;
  `tempete` : n'attaque pas à son prochain tour).
- `utilitaire` : Soin du Corps / Eau de Guérison +4 PV Body (plafonné au max) ;
  Courage +2 dés d'attaque (prochaine attaque) ; Peau de Pierre +2 dés de
  défense (fin du combat) ; Voile de Brume inattaquable (prochain tour) ;
  Vent Véloce déplacement ×2 (ce tour) ; Traverser la Pierre franchit un mur
  (vaut le déplacement). Les effets temporaires vivent en
  `personnage_conditions` (durée en tours) et sont appliqués par le moteur.

**Parchemins (S1/S4)** : option `type: "parchemin"` (`parametres:
{inventaire_id, cible?}`) si le héros en a au sac — lanceur (magicien/elfe) :
réussite auto ; non-lanceur : jet de Mind à la difficulté du sort (1-3) ;
**consommé dans tous les cas**, échec = gaspillé.

**Patinage (Skate, 2026-11-12) — offert avant le premier pas seulement.** Un parchemin dont l'effet porte
`bonus_deplacement` (le seul : *Patinage*) n'entre dans `parametres.parchemins[]` que tant que `deplacement_restant`
est nul : son +N entre dans la réserve du tour au premier pas, et après ce pas il ne donnerait aucune case. Il se lit sur
soi-même (`cible: soi`) ; son effet — les cases de déplacement en plus, la traversée des figures, ce tour seulement —
sort dans `se_deplacer.parametres.destinations`, jamais recalculé par la manette (`MoteurSorts::options()`,
`MoteurSorts::bonusDes()`, `MoteurSorts::franchitFigures()`).

`GET /api/moi` : chaque personnage expose `sorts: [{sort_id, nom, element,
type, disponible, description, image_url}]` (et l'onglet Sorts de la manette s'en nourrit ; rafraîchi
aussi via `.groupe.etat` → re-GET). **`description`** (2026-10-09) : ce que le sort
FAIT, tiré du catalogue (`sorts.description`, seedé par `SortSeeder`) — la feuille
d'information de la manette l'affiche telle quelle (`descriptionSort()` ne lit plus
aucune table côté client, et une description absente s'affiche comme absente).

**Répertoires à changer — décision publiée (Wizards of Morcar, 2026-10-06).**
Chaque personnage expose aussi `repertoires: {remplacables: [element], offerts:
[element]}`, calculé par `MoteurSorts::repertoiresChangeables()` : `remplacables`
= les éléments connus, **sauf `parchemin`** (un parchemin n'est pas un répertoire) ;
`offerts` = les trois répertoires optionnels (`protection`/`detection`/`tenebres`)
que ce héros ne connaît pas encore. Un non-lanceur reçoit `{remplacables: [],
offerts: []}`. La manette (onglet Sorts, hub seulement) affiche ces listes telles
quelles et ne re-dérive rien.

**Un même sort jamais deux fois dans le même tour (2026-11-05).** Un sort lancé est
marqué dans `etat_personnage_quete.capacites_tour` (`sort_lance:{id}`, remis à zéro à
chaque manche). Tant qu'il l'est, son entrée de `lancer_sort` reste dans la liste,
**grisée** (`disponible: false`), et le résolveur refuse un envoi forgé (422). Les
cartes le disent : *Spell Ring* « The spell may not be cast twice on the same turn »,
*Wand of Magic* « two separate and different spells ». La règle est commune : elle
vaut aussi pour un sort gardé par un talent (Chant runique) suivi d'un second sort.

### Les sorts de ZONE d'un héros (2026-11-13, `docs/plan-parchemins-glace.md`)

Un sort (ou parchemin) de héros peut toucher une ZONE au lieu d'une cible : vocabulaire `MotsClesSort` (`zone`,
`degats_fixes`, `des_degats`, `defense_applicable`, `hors_couloir`, `type_degat`), géométrie partagée avec le Dread
(`App\Partie\ZonesDeSort` — un seul calcul des cases, lu par `MoteurDread` ET par les sorts de héros).

- **`zone: "contact"`** — les 4 cases ORTHOGONALES du lanceur (jamais les diagonales). Premier client : le parchemin
  **Morsure du Froid** (*Spell Scroll — Chill*, « 1 Body Point of damage to any monster adjacent to the spellcaster
  (though not diagonally adjacent). The victim cannot defend » ; René, 2026-11-13 : TOUS les monstres orthogonaux).
- **Offre** : l'entrée (`parametres.sorts[]` / `parchemins[]`) n'a PAS de `cibles` (la zone EST la cible) et porte la
  DÉCISION `touches: [{type, id, nom}]` — les figures que le sort frappera (`id` : instance pour un monstre,
  personnage pour un héros). Elle n'est publiée que si `touches` est non vide : le menu ne propose pas un sort de zone
  qui ne toucherait rien. Une figure IMMUNISÉE au sort n'est ni dans `touches` ni dans `resultats` (comme une cible
  unique immunisée n'est pas offerte). `POST choix {option_id, parametres: {cle}}` ; si la zone a changé depuis le
  menu, 422 et rien n'est consommé. Le seul calcul des figures : `MoteurSorts::figuresDeZone()` (menu ET résolution).
  Clé `cible` du sort : `monstres_zone` (ne frappe que des monstres, Morsure du Froid) ou `figures_zone` (monstres ET
  héros, tir ami — Tempête de Glace, lot 3).
- **Résolution** : chaque figure de la zone, séparément — `degats_fixes` (sans dé) ou `des_degats` dés de combat ;
  `defense_applicable: false` = aucune défense. Dégâts par `MoteurDegats` (immunités `absorbeDegat`, réductions de
  pièce comprises). Résultat `{type: "sort", sort, zone, resultats: [{cible: {type, id, nom}, degats, pv_body_apres,
  cible_vaincue, absorbe?, modificateurs?}]}` — `type` est `"parchemin"` pour un parchemin, comme tout parchemin ;
  `zone` est le MOT de zone (`"contact"`), pas un booléen ; `cible_vaincue` vaut aussi pour un héros tombé. Journalisé,
  une phrase par figure au fil ; frappe d'une figure : `ResolveurTour::frapperSortDegats()`, le point de passage de la
  cible unique ET de chaque figure de zone.
- **Réactions du MJ** : les monstres d'une zone sont « visés » (`ResolveurTour::monstresVisesParSort()`) — Dispel,
  Dissipation, Break et Consume Magic (`ReactionsMj::auSortDeHeros()`) s'y appliquent comme à un sort ciblé. ⚠ PAS
  Mirror Magic : sa carte renvoie un sort « cast AT the Dread spellcaster » — une cible unique, qu'une zone n'a pas.
- ⚠ Corrigé au passage : un sort de héros à `zone` (autre que `salle_du_lanceur`) était OFFERT sans cible puis REFUSÉ
  « Cible requise » ; le Chant de guérison (`zone` des héros en vue) se disait « toute la salle, alliés compris ».

### L'Anneau de Sort — le sort gardé, choisi au premier tour (René, 2026-11-05)

Carte © 2024 : « While wearing this ring, you may cast one of the spells you know twice
in one quest instead of the usual one-time use. The spell may not be cast twice on the
same turn. At the beginning of each quest, you must declare which spell is stored in the
ring. » René : la déclaration se fait au **premier tour** du porteur, par une fenêtre
**imposée** ; un porteur qui ne lance pas de sorts n'en voit aucune.

- **État** — `etat_personnage_quete.anneau_de_sort` (JSON, **colonne**, porté par le
  snapshot) : `null` = fenêtre ouverte (premier tour de la quête) ;
  `{sort_id, nom, relance: bool}` = déclaré (`relance` : le second lancer est encore
  dû) ; `{ferme: true}` = premier tour passé sans déclaration, l'anneau ne sert pas
  dans cette quête. La fenêtre se ferme à la réouverture de la manche
  (`ResolveurTour::ouvrirNouveauTour()`), pour tous.
- **Menu FORCÉ** — porteur (anneau équipé), fenêtre ouverte, au moins un sort non épuisé :
  une seule option, `anneau_de_sort` (`type: anneau_de_sort`, `creneau: interaction`,
  **`imposee: true`**), `parametres: {sorts: [{cle: "sort:{id}", sort_id, nom, element,
  disponible: true}]}` — la **liste blanche** relue par le résolveur. `situation` le dit.
  La manette ouvre la liste d'elle-même quand l'option porte `imposee`, sans bouton de
  retour. Le résolveur refuse tout autre geste tant que la déclaration est due (422).
- **Choix** — `POST /choix {option_id: "anneau_de_sort", parametres: {cle}}` : gratuit,
  le tour continue. Payload `{type: "anneau_de_sort", sort: {id, nom}}`, au fil
  (`JournalCombat::TYPES`).
- **Lancer** — le sort déclaré, lancé avec l'anneau porté, n'est **pas épuisé** la
  première fois (`resultat.sort_preserve: "anneau_de_sort"`), puis grisé jusqu'à la fin
  du tour (règle commune ci-dessus) ; le lancer suivant l'épuise. Aucun autre sort n'est
  gardé par l'anneau.

**La Baguette de Rappel (*Wand of Magic*)** : « This magical wand allows the Elf or
Wizard to cast two separate and different spells on his turn instead of one single
spell » (texte retenu par René, 2026-11-05). Portable par l'**Elfe** et le **Magicien**
seulement (tag `talisman_elfe_magicien`) ; deux sorts **différents**, par la règle commune.

## Clôture de campagne (doc 05 §6)

Fenêtre de clôture (cache, comme le marché) ouverte : automatiquement à la
**victoire du boss final** (broadcast `.cloture.ouverte`), ou par un membre au
**hub**. À l'ouverture manuelle, l'`issue` est **dérivée de l'état de la
campagne** (jamais du seul corps de requête, pour qu'une fin gagnée/perdue ne
soit jamais mal étiquetée) : `victoire` si le boss final est vaincu, `echec` si
la dernière quête est **échouée** (TPK doc 05 §6 : l'or à partager est alors
`quetes.or_initial` de la quête échouée, plafonné à l'or restant), sinon
`abandon` (fin décidée saine, pot complet). Le drapeau `abandon: true` reste
réservé à une campagne réellement échouée (422 sinon). 422 si une quête est en cours.

**Après la victoire finale** (`Groupe::victoireFinaleAcquise()` : boss final `terminee`, arc épuisé — 2026-10-16) :
la clôture est la **seule issue**. Aucune quête ne démarre (422 `pret` sur `POST /pret`, 422 `groupe` sur
`POST /quetes`, membre comme table), aucun tour de Hopekins Rest n'est publié (`/moi`, `/etat`) ni accepté
(`PUT …/faveurs/lieu`, 422 `phase`). `DELETE /cloture` annule la fenêtre sans rouvrir le départ : le groupe reste au
hub, et `POST /cloture` la rouvre (issue `victoire`).

**Faveurs de Hopekins Rest : elles ne survivent pas à la campagne** (décision de René, 2026-10-16 : « aucune
récompense, car on ne suit pas l'histoire réelle »). Toutes les issues (victoire, échec, abandon, arrêt d'urgence)
passent par `ClotureCampagne::purger()` : chaque héros de la campagne, actif OU parti en cours de route, voit ses
faveurs relâchées (`FaveursHopekins::relacherCampagne()`), effets défaits, PV max compris (+2 de *Dewdrop Inn*),
avant la remise à plein. Aucune ligne `personnage_faveurs` ne subsiste ; une autre campagne en cours n'est pas touchée.

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| POST | /groupes/{identifiant}/cloture | {abandon?: bool} | ouvre la fenêtre |
| GET | /groupes/{identifiant}/cloture | — | EtatCloture, ou `{cloture: null}` (200) si aucune fenêtre ouverte (même sonde de rattrapage que le marché, pas de 404) |
| PUT | /groupes/{identifiant}/cloture/repartition | {inventaire_id, personnage_id} | réassigne un équipement (annule les confirmations) |
| POST | /groupes/{identifiant}/cloture/confirmation | — | confirme ; tous confirmés → finalisation |
| DELETE | /groupes/{identifiant}/cloture | — | annule la fenêtre (rien appliqué). Après la victoire finale, le groupe reste au hub SANS quête possible (`POST /pret` et `POST /quetes` refusés) : la clôture reste la seule issue, `POST /cloture` la rouvre. Annule aussi une fenêtre d'abandon ouverte par un membre. |
| POST | /groupes/{identifiant}/cloture/urgence | — | **arrêt d'urgence** : finalise IMMÉDIATEMENT, sans confirmation d'aucun joueur — **membre OU table**, à tout moment (y compris en pleine quête). Menu d'urgence du narrateur, écran de table. Issue `abandon`, or_a_partager = or courant, aucune réassignation d'équipement (chacun garde ce qu'il porte) — sinon même finalisation que ci-dessous (job, historique, purge, `.cloture.terminee`) |

**EtatCloture** : `{issue: "victoire|echec|abandon", or_a_partager,
parts: [{personnage_id, nom, joueur_id, montant}] (parts égales, reste réparti
unité par unité aux premiers), equipements: [{inventaire_id, nom, categorie,
rarete, personnage_id}], confirmations: [{joueur_id, pseudo, confirme}]}`.

**Finalisation** (job, atomique côté données) :
1. réassignations d'équipement appliquées ; 2. or commun réparti vers
`personnages.or` ; 3. **résumé de campagne généré AVANT la purge** (skill MJ
`ResumeCampagne` depuis le journal ; repli sans LLM : résumé factuel — quêtes,
boss, or, issue) ; 4. une ligne `personnage_historique` par héros (groupe_nom,
theme, resume, issue, niveau_atteint, termine_le) ; 5. **faveurs de Hopekins Rest
relâchées** (`FaveursHopekins::relacherCampagne()`, tout héros du pivot, actif ou
parti en cours de route : effets défaits — mercenaire offert retourné, répertoire
d'*Arcane Library* retiré, +2 PV de *Dewdrop Inn* réconcilié par le point de passage
des plafonds — puis lignes supprimées ; *Witch's Hut* n'est pas une faveur tenue, sa
potion reste au sac) ; 6. détachement (`groupe_actif_id` null), **personnages remis à
plein** (pv_body/pv_mind au max, sorts tous `disponible`, conditions/buffs effacés —
victoire, échec ou abandon referment l'ardoise) puis **purge complète** : quetes, cartes,
instances_monstres, etat_personnage_quete, evenements, snapshots, caches de
phase, le groupe lui-même, et les points **Qdrant** du group_id (best-effort
si Qdrant est joignable). Broadcast final `.cloture.terminee`
({resumes: [{personnage_id, resume}]}) — les clients retournent à l'accueil.

**Groupe vide** (doc 05 §6) : quand le dernier joueur quitte (départ libre ou
retrait voté), même purge automatique, sans cérémonie ni résumé.

Broadcasts canal `groupe.{identifiant}` : `.cloture.ouverte` (EtatCloture),
`.cloture.maj` (EtatCloture), `.cloture.terminee`.

## Snapshots & reprise (doc 12 §4, doc 05 §6 TPK)

Le moteur **snapshotte automatiquement** l'état vivant dans la table
`snapshots` (`groupe_id, sequence_evenement, etat JSON`) : au **démarrage de
chaque quête** (étiquette `debut_quete`) et à chaque **nouveau tour** (étiquette
`nouveau_tour`, après la phase des monstres). L'état sérialisé contient tout ce
qu'il faut pour rejouer : groupe (or, phase, quete_courante_id), quête, carte
(grille + état des pièges), instances de monstres (PV, positions, états,
conditions), etat_personnage_quete, et pour chaque héros actif : PV, sorts
(disponible), conditions, inventaire (lignes + quantités). Rétention : les
snapshots d'une quête sont **purgés à la fin de la quête** (seul celui de
`debut_quete` de la quête courante et le dernier `nouveau_tour` sont
conservés pendant la quête — départ playtest).

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| GET | /groupes/{identifiant}/snapshots | — | liste : [{id, etiquette, sequence_evenement, created_at}] |
| POST | /groupes/{identifiant}/reprise | {snapshot_id?} | restaure l'état (défaut : snapshot `debut_quete` de la dernière quête échouée — le « recharger » après TPK) — **membre OU table** (le bouton « Recharger la quête » est sur l'écran de table, même règle que la clôture) |
| POST | /groupes/{identifiant}/quete/redemarrer | — | **redémarrage volontaire** de la quête EN COURS depuis son snapshot `debut_quete` — **membre OU table**, à tout moment, contrairement à `/reprise` AUCUNE condition d'échec n'est exigée. Menu d'urgence du narrateur, écran de table (« ça va très mal »). 422 si aucune quête en cours ou snapshot introuvable |

**Reprise** : 422 si une quête est en cours ET non échouée (on ne recharge pas
en pleine partie réussie) ; restauration atomique en transaction : l'état
vivant est réécrit depuis le snapshot, la quête repasse `en_cours`, le journal
reçoit un événement `systeme` `{action: "reprise", snapshot_id}` (le journal
n'est JAMAIS tronqué — source de vérité, doc 07), broadcast `.groupe.etat` +
re-dispatch narration/menus. Le TPK (doc 03/05) devient donc : quête `echouee`
→ le groupe **vote ou choisit** : `POST reprise` (recharger) ou
`POST cloture {abandon: true}` (abandonner).

**Redémarrage volontaire** (`/quete/redemarrer`) : même restauration
atomique que la reprise (même méthode moteur, `App\Partie\Sauvegarde::restaurer`),
journal `{action: "quete_redemarree", snapshot_id}` pour le distinguer d'une
reprise après TPK — mais **sans la garde de phase** de `/reprise` : utilisable
au milieu d'une quête saine, pas seulement après un échec. C'est le bouton
« Recommencer la quête actuelle » du menu d'urgence du narrateur.

## Sorts de Dread & capacités des boss (doc 09 §4 — tout dans le tour scripté)

Aucun nouvel endpoint : le **comportement scripté (C2)** des sous-boss/boss
s'enrichit. Priorité d'un lanceur à son tour : sort de Dread s'il reste des
**usages** (colonnes `instances_monstres.usages_dread` /
`invocation_dread_utilisee` / `fuite_dread_utilisee`, réarmées au démarrage de
quête — départ playtest : sous-boss 2, boss 3) et qu'une cible vaut le coup,
sinon capacité, sinon déplacement+attaque normal. Le moteur décide et résout ;
l'IA ne fait que narrer (les payloads de narration portent le détail).

Quatre règles cadrent le choix, et elles sont symétriques de celles des héros :

- **Ligne de vue obligatoire** pour tout sort à cible unique, figures
  interposées bloquantes — même filtre que les sorts de héros (LR p. 14). Un
  héros dans une salle jamais ouverte n'est pas une cible. ⚠ Un sort de **zone**
  ne la demande pas : « all heroes in the same room » n'épargne pas celui qui se
  tient derrière une armoire. La Fuite fait aussi exception — elle s'éloigne de
  TOUS les héros debout, visibles ou non.
- **Le boss final tourne dans un pool** : `gabarits_quete.structure.rencontre_finale.archetypes`
  est une **liste** de clés d'archétype, parcourue par ROTATION sur
  `(id du groupe + position d'arc)` — pas un tirage : un boss est un placement,
  il doit rester le même après un « Recommencer la quête » ou une reprise. Le
  singulier `archetype` reste lu. Sans pool exploitable, repli historique sur le
  leader de coût du palier. ⚠ Le champ existait depuis la 3.8 et n'avait jamais
  été rempli : le Seigneur fermait toutes les quêtes et aucun lanceur nommé
  n'apparaissait jamais.
- **`sorts_dread.palier` est un tier MINIMUM**, et il en existe **trois** :
  `base` · `sous_boss` · `boss`. Le palier `base` est né des extensions, qui
  donnent la magie à des créatures ordinaires (Cultiste du Dread, Spectre,
  Tisseur putride — doc 18). Un monstre de tier `base` qui porte un répertoire
  reçoit **1 usage** par rencontre.
- **Le choix se fait par MÉCANIQUE, jamais par nom de sort.** `sortUtilisable()`
  filtre (zone vide, couloir interdit, personne à soigner, verrou consommé) puis
  `scoreSort()` note par famille — une zone qui prend plusieurs héros passe
  devant tout, puis les dégâts, le contrôle, les renforts, le soin, et la fuite
  en dernier. À égalité, l'ORDRE DU RÉPERTOIRE tranche.
- **Une zone se choisit sur sa zone réelle**, jamais sur le nombre de héros
  debout : `casesDeZone()` est le seul point de passage du choix ET de la
  résolution.

**Sorts de Dread — 22 sorts, un par CARTE OFFICIELLE** (`dread_spells.pdf`,
29 cartes, doc 09 §4bis). ⚠ Le *Trait de Chaos* a été **supprimé** le
2026-09-04 : il n'existait sur aucune carte. Les sept cartes non portées sont
recensées dans `config/cartes.php` (section `dread`) et exposées par
`GET /api/guide`, chacune avec la mécanique qui lui manque.

| Type | Sorts | Résolution |
|---|---|---|
| `degats` | Boule de Flammes, Tempête de feu, Éclair de Chaos, Morsure de Froid, Canaliser l'Effroi, Tempête de Glace | montant **fixe** réduit par des d6 bruts (`des_rouges`), paliers sur un d6, ou dés de combat |
| `controle` | Sommeil, Frayeur, Tourmente, Commandement, Nuée d'Effroi, Choc Mental, Feux de l'Effroi, Étreinte des Ronces | pose une condition ; sortie par **rupture**, pas par compteur |
| `invocation` | Invocation de morts-vivants / d'orques / de loups / de spectres, Réanimation | composition tirée sur un **d6** (`table_d6`) |
| `soin` | Apaisement, Restauration de l'Effroi | rend au plus ce qui a été **perdu** |
| `fuite` | Fuite | case libre la plus éloignée |
| `destruction` | Rouille | **détruit** une pièce de métal portée, définitivement |

⚠ **La résistance a changé de nature.** Aucune carte du paquet n'accorde un jet
de Mind **au lancer** : le sort prend, et c'est sa **poursuite** qui est
contestée. Cinq cartes donnent « 1 d6 par point de Mind, un 6 libère »
(`rupture_6_par_mind`), une sixième « 1 d6, 5 ou 6 » (`rupture_5_6_un_de`,
*Dreadlights* — elle ne parle pas du Mind du tout). La rupture est tentée
**immédiatement**, puis **à l'ouverture de chaque tour**.

⚠ **Payload unifié.** Un sort de Dread rend toujours
`{type: "sort_dread", sort, resultats: [...]}` — une entrée par victime, même
quand il n'y en a qu'une. Les clés par victime (`cible`, `degats`, `modificateurs` (2026-11-12, la réduction d'un coup : Brassard de Glace), 
`pv_body_apres`, `cible_tombee`, `effet_applique`, `contresort`,
`rupture_immediate`, `absorbe`) vivent **dans `resultats[]`**, plus au niveau
racine : un sort de contrôle peut désormais prendre toute une salle, et deux
formes de payload pour la même famille finissent par diverger. S'y ajoutent
`cases_affectees` (zones uniquement), `monstres_touches` (tir ami du MJ),
`invoques`+`de`, `releves`, `soin`+`sur_soi`, `vers` selon la famille.

⚠ **Deux nouveaux payloads d'ouverture de tour**, remontés dans
`resultat.tour_monstres.actions` et journalisés :
`{type: "rupture_sort_dread", personnage_id, nom, condition, rompu, faces, seuil}`
et `{type: "tour_perdu", personnage_id, nom, cause}`. Un jet de dés que
personne ne voit n'a pas eu lieu pour la table.

⚠ **Un troisième, `{type: "phase_rejouee"}` (2026-10-31, René : « on le corrige »).**
Aucun héros, ni allié qu'il contrôle, ne peut agir à l'ouverture du round (gel,
Étourdi, loup) : Zargon joue un tour de plus. Le payload précède la phase
rejouée dans la même liste ; le round suivant rend la main au premier héros
qui peut agir, ou au premier allié libre. Phrase du fil : « Aucun héros ne peut
agir : Zargon joue encore ». Il est journalisé comme `tour_perdu` (le rejeu le
relit). Jamais émis avec un héros ou un allié capable d'agir.

⚠ **Le PREMIER round aussi (2026-11-12, René : « applique en campagne et en arène »).** Les effets de début de
tour du héros (`ResolveurTour::ouvrirTourDesHeros()` : jet du loup-garou, ruptures de sort de Dread, gel, Étourdi,
Terreur) ne passaient qu'au passage d'un round au suivant — jamais à l'ouverture du round 1. Une malédiction du
loup-garou, qui survit d'une quête à l'autre (« at the start of EVERY turn »), ne faisait donc pas son jet au
premier round de chaque quête. Ils passent maintenant aussi à l'ouverture du round 1
(`ResolveurTour::ouvrirPremierRound()`, même point de passage) : en campagne au démarrage de la quête, en arène
AVANT l'activation d'ouverture du Defender — le même ordre que `ouvrirNouveauTour()` aux rounds suivants (jet, puis
nouveau tour, puis Defender). Mêmes payloads (`tour_perdu`, `rupture_sort_dread`, jet de malédiction,
`phase_rejouee`…), journalisés et diffusés au fil et à la table — l'activation d'ouverture du Defender, que le
démarrage jetait, l'est aussi désormais. Le snapshot `debut_quete` est pris APRÈS cette ouverture : une reprise ne
rejoue aucun jet. Monster vs Monster : aucun héros, rien de changé.

⚠ **Relèvement par le Corps — mode Story de *Jungles of Delthrak* (décision de
René, 2026-10-09).** `{type: "regain_corps", personnage_id, nom, pv_body,
releve: true}` : à l'ouverture du round, un héros à terre gagne 1 point de Corps
et SE RELÈVE, si aucun monstre n'est actif (la définition de la fin de combat)
et si au moins un autre héros est debout (`ResolveurTour::relevementsStory()`).
Même remontée que les deux payloads ci-dessus (`tour_monstres.actions`, ou
`ouverture_de_tour` round sans monstre), journalisé ; la scène « se relève » sur la
table vient de l'observateur `tombe` (`AnnonceurChute`), pas de ce payload. Le
soin d'urgence ne change pas : la réaction `soin_urgence` offre déjà les sorts de
soin disponibles au héros qui tombe, sans condition sur `a_joue`.

⚠ **La Rouille est le seul sort dont l'effet SURVIT À LA QUÊTE.** « Not
effective against artifacts » : `effet.detruit` déclare la matière
(`objets.metallique`), les emplacements visés (mains + casque) et l'exemption
des artefacts. La pièce quitte l'inventaire et `Equipement::recalculerCombat()`
remet `des_attaque`/`des_defense` à jour — ce sont des **colonnes**, pas un
calcul à la volée. Payload : `resultats[0]` porte `objet_detruit`,
`emplacement`, `des_attaque_apres`, `des_defense_apres`.
⚠ `objets.metallique` a changé de portée avec elle : la colonne marque
désormais **toute pièce dont un lecteur peut lire la matière** (épées, haches,
brassards compris), et les deux lecteurs de classe sont **bornés à la catégorie
`armure`** — sans quoi le Druide et le Rogue auraient perdu toute arme de métal.

⚠ **Nouveau type d'option de menu** : `liberer_entraves` (*Étreinte des
Ronces*) — coûte l'**action**, porte `parametres.cibles` (soi + voisins
entravés) comme `soin_allie`, et le résolveur revalide contre cette liste
blanche. Payload : `{type: "liberer_entraves", cible, sur_soi}`.

⚠ **Cible adjacente pour les potions** (René, 2026-09-11, en jouant — « il
faudrait pouvoir cibler le joueur actuel ou un joueur adjacent »). Nouveau mot
`heros_adjacent` dans le vocabulaire `cible` de `MotsClesSort`/
`MotsClesEquipement::CIBLE` — le porteur OU un héros ORTHOGONALEMENT adjacent
(`Grille::sontAdjacentes()`, diagonales exclues, même convention que relever un
allié tombé). Vingt-et-une potions le portent dans `effet.cible` (toutes sauf
l'Élixir de Vie et la Poudre d'Invisibilité, déjà `heros`/`activable` et
inchangées) ; l'entrée `utiliser_objet` d'une potion ainsi ouverte publie donc
désormais `parametres.objets[].cibles` — **rien de neuf côté forme**, c'est le
même patron que les artefacts activables (`parametres.cibles` par entrée, 3ᵉ
niveau de la manette qui ne s'ouvre que si l'entrée en porte). Conséquence
assumée : une potion `heros_adjacent` demande désormais TOUJOURS un `cible_id`
— même pour se la boire soi-même quand personne d'autre n'est à contact —,
exactement comme la Poudre d'Invisibilité le demandait déjà.
⚠ **La restriction de classe d'une potion suit désormais qui BOIT, jamais qui
la sort du sac** : `MoteurPotions::boire()` prend un 4ᵉ paramètre `$cible`
(le buveur, `$personnage` par défaut) et vérifie `estAccessible()` contre LUI.
Un Barbare peut tendre sa Potion de rage guerrière (réservée au Barbare) à un
magicien adjacent — refusé, c'est le magicien qui boirait — et à l'inverse un
magicien peut PORTER la même potion (trouvée en fouille) et la tendre à un
Barbare adjacent — acceptée, c'est le Barbare qui boit. `ciblesObjet()` filtre
déjà la liste blanche par cette même règle, donc le cas refusé n'apparaît même
pas dans le menu. Payload `resultat.potion` gagne `porteur_id` (nullable,
présent seulement quand potion et buveur diffèrent) pour que la table/le
journal distinguent « X boit » de « X tend sa potion à Y ».

**Capacités** (`monstres.capacites` JSON) : Invocation (comme le sort, sbires
de base — payload `{type: "capacite_dread", capacite: "invocation", invoques}` ;
elle ne coûte **aucun** usage de Dread, partage le verrou 1×/rencontre du sort
et ne se déclenche pas au contact d'un héros) ; Frappe de zone (l'attaque touche TOUS les héros adjacents, un jet
par cible) ; Régénération (+1 PV Body au début de son tour, plafonné) ;
Résistance magique (+2 dés de défense contre les sorts de dégâts des héros) ;
Charge (si hors contact et joignable : déplacement + attaque à +1 dé).

⚠ **First Light — carte Dragon** (2026-09-30, docs/plan-first-light.md ; **tour
fractionné construit le 2026-10-16**) : `vol_draconique` (*Draconic Flight*). Texte
de la carte, FL-Q p. 7 : « The dragon may take partial movement, perform an action,
and then finish its movement. The dragon's powerful wings allow it to move through
squares occupied by heroes and monsters, though it cannot end its movement on an
occupied square. » Le CHEMIN traverse les FIGURES, jamais le mobilier ni les murs.
**Un seul budget** (`monstre.deplacement`, en POINTS) coupé en **deux jambes autour
d'UNE action** — lecteur `MoteurDread::tourDraconique()`, en tête de l'action Dread
(il remplace le sort seul et le vol d'un bloc).

*Règle de coupure* (écrite, simple) : le moteur suit le trajet d'approche case par
case, départ inclus, et coupe à la **première case libre** d'où le tour a une action
— un sort lançable D'ICI (le choix `choisirSort()`, évalué à cette position, compteur
et « à volonté » compris), ou, après au moins un pas, un héros au contact (le coup).
Le sort prime. Après l'action, la jambe 2 dépense ce qui reste du budget vers le
héros le plus proche ; **après un coup, pas de jambe 2** (au contact, on ne s'éloigne
pas de sa proie). Aucune action sur le trajet : une seule jambe, sans action. Au
contact dès le départ, le vol ne marche pas (rien à traverser) : seul un sort peut
partir, et le coup reste à la résolution normale. Jamais d'arrêt sur une case
occupée ni interdite à l'arrêt (mare, brasier) : `Grille::empriseArretPossible()`.

*Payloads, dans cet ordre* (à plat dans `tour_monstres.actions`) :
1. **jambe 1** (seulement si elle parcourt au moins une case) —
   `{type: "deplacement_monstre", id, monstre, depart, chemin, vers, vol: true, jambe: 1}` ;
2. **l'action** — soit `{type: "sort_dread", ...}` (signé du lanceur, forme inchangée),
   soit `{type: "vol_draconique", instance_id, monstre, cible, touches, boucliers,
   degats, pv_body_apres, cible_tombee, ...}` : le COUP, **sans** `depart` ni `vers`
   (le mouvement est dans la jambe 1) ;
3. **jambe 2** — `{type: "deplacement_monstre", ..., vol: true, jambe: 2}`, après un
   sort seulement.
Sans action : une seule `deplacement_monstre` avec `vol: true` et `jambe: null`.
Le fil dit « prend son vol — N cases », « achève son vol — N cases », « fond en vol
et avance de N cases ». La table fait marcher chaque jambe comme une marche
(`EtatGroupe.mouvements`, deux trajets de la même figurine, dans l'ordre) : la scène
d'un sort attend la marche qui le PRÉCÈDE dans le tour, jamais celle qui le suit
(`SceneDeTable::depuisResultat()`). Le coup, lui, attend sa jambe 1 comme avant.

`sort_a_volonte` (capacité PARAMÉTRÉE, `{sort: "Boule de Flammes"}`) : ce sort
échappe au compteur `usages_dread` pour l'instance qui la porte — chaque lancer
coûte toujours l'action du tour, et le payload reste `{type: "sort_dread",
...}` sans changement de forme. Divergence assumée : le Spectre, dont la carte
dit aussi « at will », reste bridé à `USAGES_BASE` — ce lot ne le touche pas.

**Une fois par quête, pour toute figure (2026-10-31).** Aucun champ de payload n'est ajouté : une figure ne relance plus un sort déjà lancé dans la quête (`instances_monstres.sorts_dread_lances`, dans le snapshot). Les exceptions sont celles que le texte écrit, et seulement celles-là : le « à volonté » (jamais compté), la réserve de cartes (`reserve_cartes`, sa propre dérivation) et le compte nommé (`sorts_uniques` à compteur). Le payload `sort_dread` d'un second lancer du même sort n'existe donc plus pour une figure ordinaire.

**Sorciers du Dread de Wizards of Morcar — vague 2A (Storm Master, High Mage,
Necromancer, 2026-10-08).** Capacité `sorts_uniques` : « Each spell may only be
used once per quest […] a full set of six spells » — `usages_dread` = taille du
répertoire, `instances_monstres.sorts_dread_lances` (JSON, dans le snapshot) liste
les sorts dépensés ; le verrou 1×/rencontre des invocations est levé pour eux.
Tous les payloads restent `{type: "sort_dread", sort, ...}` ; formes ajoutées :
- Murs magiques (*Muraille de glace/de flammes*) : `{mur_magique: true, cases: [2×{x,y}],
  mobilier: {index, nom, pv_body, defense_dice}}` — le MÊME mobilier attaquable que
  le *Mur de Pierre* des héros (`MoteurMobilier::poserMurMagique()`), publié par
  `carte.mobilier` comme lui.
- *Foudroiement* / *Tremblement de terre* : `resultats[]` + `cases_affectees` comme
  un rayon ; `mur_annule: {nom, x, y}` quand la ligne a rencontré un mur magique
  (« both spells are cancelled »).
- *Ouragan* : `{repousse: {personnage_id, nom, de, vers, cases, declenchements[]}}`
  (`declenchements` = les payloads de piège déclenchés en route, même forme que
  `piege_declenche`).
- *Désapprentissage* : `{oubli: {cible, sort_oublie}}` (même table `sorts_oublies_de_quete`).
- *Vent voleur* / *Corrosion* : `resultats[0].objet_detruit` ; `arrache: true` pour le vent.
- *Relève des morts* (réactif, **sans action**) : `{reaction: "mort_de_monstre",
  sans_action: true, releve: {monstre, x, y, squelette_id}}` ; publié aussi sous
  `reaction_dread` dans le payload de l'attaque qui a tué (`attaque_monstre`).
- *Invocation de momie* / *Appel des squelettes* : `invoques` sans `de` (renfort fixe).
Payloads de tour ajoutés : `{type: "possession_deplacement", personnage, de, vers,
vers_monstre, pieges_declenches}` (le héros *Possédé* est déplacé par le moteur, résultat
de son action ; `pieges_declenches` porte les pièges croisés, vide sinon) et `{type: "conditions_levees", levees: [{personnage_id, nom, condition}]}`
(grésil retombé en tête de la phase des monstres, dans `tour_monstres.actions`).
Nouveau type d'option de menu : `attaquer_liens` (*Liens magiques*, créneau action),
`parametres.cibles: [{id, nom, soi}]` = liste blanche ; payload `attaque_mobilier`
(`mobilier: "Liens magiques de …"`, `detruit`). Nouvelles conditions (`conditions[]`
d'EtatGroupe) : *Grésil aveuglant*, *Ligoté*, *Possédé*.

**Orc Warcaster et Artificer, créatures de la boîte — vague 2B (2026-10-08).**
Mêmes règles que la vague 2A (`sorts_uniques`, un sort une seule fois par quête).
Formes de `sort_dread` ajoutées :
- *Appel des orques / des gobelins* : `invoques[]` (chaque entrée porte désormais
  `instance_id`) + `activation_immediate: [id…]` — ces créatures jouent **dans la
  foulée du lanceur**, leurs actions suivent le sort dans `tour_monstres.actions`
  (« may move and attack immediately »). *Invocation de golem* / *Appel du
  Dreadshifter* : `invoques[]` sans `activation_immediate`.
- *Esprit de vengeance* : `resultats[]` comme tout sort à dés ; la cible n'est pas
  forcément en ligne de vue (seul sort dans ce cas).
- *Bouclier de protection* / *Lames aiguisées* : `{renforts: {creatures[], volee:
  defense|attaque, des, duree}}`. *Orque berserker* : `{double_tour: {monstre,
  instance_id}, activation_immediate: [id, id]}` — l'orque joue son tour DEUX fois
  à la suite du lanceur (deux actions dans `tour_monstres.actions`), jamais trois.
- *Parchemins de Morcar* : `{amelioration: {jetons_ombre: 3}}` ; *Marteau de la
  Ruine* : `{amelioration: {bonus_attaque: 2, se_brise_sans_degat: true}}`.
- *Drain de vie* : `resultats[]` (par héros : `{cible, de, touche, degats,
  pv_body_apres}`), `monstres_touches[]` (créatures du lanceur prises dans la zone,
  `{monstre, de, touche, degats}`) et `drain: {pv_rendus, pv_body_apres}`.
- *Implorer les puissances du Dread* (réactif, sans action — publié sous
  `reaction_dread` du coup qui tue, comme *Relève des morts*) : `{reaction:
  "zero_pv_du_lanceur", sans_action: true, de, issue: ignoree|invoque|froid,
  invoques[]?, resultats[]?}`.
Événements automatiques annoncés par `{type: "effet_dread", mecanique, texte, ton}`
dans `tour_monstres.actions` (et au journal) : jeton d'ombre absorbé, *Marteau*
brisé, bouclier dissipé, lames émoussées, **coup de corne** — le serveur décide le
texte. Un coup absorbé par un jeton rend `reaction_monstre: "jeton_ombre"` dans le
payload de l'attaque. `attaque_monstre` gagne `marteau_brise: true` quand le coup
du lanceur n'a rien retiré. **EtatGroupe** : `entites[].conditions[]` d'un monstre
publie, sous leur libellé, `Parchemins de Morcar (N jetons)`, `Marteau de la Ruine
(+2 dés d'attaque)`, `Bouclier de protection (+1 dé de défense)`, `Lames aiguisées
(+1 dé d'attaque)` (`MoteurDread::etiquettesDread()`).

**Embuscade du Dreadshifter** (`capacites: [embuscade]`). Un Dreadshifter posé à la
génération est **un coffre** : un meuble `Coffre` sur sa case (`carte.mobilier`,
indiscernable d'un coffre ordinaire — il n'est ni fouillable ni attaquable), la
créature absente de `entites` (`revele = false`). Quand un héros entre dans l'une
des 8 cases autour, la réponse du déplacement porte `embuscades: [{type:
"embuscade", monstre, instance_id, declencheur: {personnage_id, nom}, etait:
"coffre", position: {x, y}, action: <payload de son tour, immédiat>}]` ; le coffre
disparaît de `carte.mobilier`, la créature rejoint `entites`. Seul le déclencheur
« un héros entre dans les 8 cases » de la carte est porté, et seul le coffre (pas
la porte).

**Coup de corne du Minotaure** (`capacites: [coup_de_corne]`). Quand un héros
**finit son tour** dans l'anneau de 10 cases autour du Minotaure (figure de 2
cases), la réponse de l'action qui clôt le tour porte `coups_de_corne: [<payload
`attaque_monstre`> + {mecanique: "coup_de_corne"}]` (2 dés d'attaque, jet de
défense ordinaire), précédé d'un `effet_dread` au journal. Pas de coup s'il est
endormi, paralysé ou enchaîné.

**Tir au choix** (`capacites: [tir_au_choix]`, 2026-10-09 — Gruulob dans ses DEUX
formes : « they may choose to fire at range at any hero in their line of sight »).
Un monstre de mêlée qui porte ce trait TIRE sur place, à distance, sur le héros le
plus avantageux qu'il voit (même choix que `tirerSiCibleEnVue()`), avec ses dés
d'attaque ordinaires — `attaque_monstre` porte alors `portee: "distance"`. Dès qu'une
figure (héros ou allié) est à son CONTACT, il frappe au corps-à-corps comme tout
monstre. Il ne RECULE jamais pour tirer : le recul est le trait de l'archer
(`portee: distance`), pas celui-ci. Le choix est toujours « tirer » : le serveur
tranche, jamais l'IA.

**Le patron TOURELLE et les quatre adversaires nommés de *Jungles of Delthrak*** (René,
2026-10-15 — `docs/regles/bestiaire-et-rencontres.md`, `docs/regles/carte-donjon.md`).
Vocabulaire fermé `App\Engine\MotsClesAdversaires` (onze clés, chacune avec son lecteur).

- **Figure immobile = `deplacement: 0`** (`Monstre::estImmobile()`). Aucune clé de plus sur
  `entites[]` : c'est le catalogue qui le dit (`des_attaque`, `emprise`… inchangés). Elle n'avance
  jamais — pas de `deplacement_monstre` pour elle ; elle frappe ce qui est à sa portée ou ne fait
  rien. **Placement** : en SALLE seulement (jamais en couloir), hors parvis d'une porte, d'un
  levier ou d'une épreuve, la salle restant connexe et au-dessus du plancher de cases jouables.
  `carte.grille.spawn_figures_fixes` (liste `{x, y}`, sous-ensemble de `spawn_monstres`) est
  **interne** : jamais publiée par `EtatGroupe::carte()`, lue seulement par `DemarreurQuete`.
- **Tourelle** (`capacites: [tourelle]` — *Guardian Effigy*, Against the Ogre Horde p. 27).
  Chaque tour du MJ, elle fait feu sur un héros en ligne de vue (figures bloquantes), **au contact
  comme à distance, aux mêmes dés** : `attaque_monstre` porte `portee: "distance"` ET
  **`tourelle: true`** — le fil dit « fait feu sur », la table « Tourelle — fait feu depuis son
  poste ». Sans héros en vue : rien.
- **Météore** (`capacites: {meteore: {des_attaque: 2}}` — Qwindrak the Warlock, livret de quêtes First
  Light p. 31, note C : « Each time a hero casts a spell or makes an attack against him, Qwindrak hurls
  a meteor at them. Roll 2 Attack dice for each meteor. »). Porté par la **fiche d'origine** : chaque
  forme de la pioche le garde (`InstanceMonstre::ligneDeReference()`), y compris le Dragon. Chaque
  ATTAQUE d'un héros dont la cible est la figure, réussie ou non, et chaque SORT d'un héros dont les
  cibles visées la comprennent, lui valent un météore : 2 dés d'attaque contre ce héros, sa défense
  normale. Seuls les HÉROS déclenchent (ni allié, ni mercenaire, ni compagnon). Le météore part
  **après la résolution de l'action**, et seulement si la figure est encore `actif` : la chute du Dragon
  achève Qwindrak, et la victoire n'a pas de météore. Son coup est une `attaque_monstre` avec
  **`meteore: true`** et `portee: "distance"` (il est lancé de loin), journalisée comme toute attaque
  de monstre. Le résultat le porte dans **`meteores`** (liste plate, `attaque_monstre` chacune) ; une
  riposte (*Représailles*) le porte dans `frappe.meteores`. Le fil le dit « Un météore de … » ; la
  scène de table « Météore de … sur … » (genre `attaque`).
- **Immunité aux sorts** (`immunite_sorts`, totale : Effigy ; `immunite_conditions: [endormi,
  saute_tour]`, partielle : Scion). Le **menu** n'offre pas la créature comme cible (une entrée
  de sort sans cible légale disparaît) ; un sort de **zone** ou de **rayon** passe sans l'atteindre
  et le DIT : `touches[]` porte `{type: "monstre", instance_id, nom, immunise: true}` (zone) et
  `{…, degats: 0, vaincu: false, immunise: true}` (rayon de sort — pas la technique du Moine,
  qui n'est pas un sort). Les sorts du Dread (collatéral, soin, drain) l'épargnent aussi.
- **Apparition à la vue** (`apparait_a_la_vue` — *Dread Skull*, G1798 ; **aucune ligne de catalogue
  ne la porte encore**, `MotsClesAdversaires::SANS_DONNEE`). La figure attend `revele = false` ;
  la réponse d'un déplacement ou de toute action porte `apparitions: [{type:
  "apparition_a_la_vue", monstre, instance_id, declencheur: {personnage_id, nom}, position: {x, y},
  action: <son tir, immédiat>}]` dès qu'un héros la VOIT — **chaque case du chemin** compte. Elle
  n'est jamais révélée à l'ouverture de la porte.
- **Silencing Snare** (`filet_silencieux: {sort}` — Deathspinner). Quand un héros **finit son
  tour** en sa ligne de vue, la réponse de l'action qui clôt le tour porte `filets_silencieux:
  [{type: "filet_silencieux", monstre, instance_id, cible: {personnage_id, nom}, sort}, <payload
  sort_dread>]` : une annonce, puis le sort lancé SANS action ni usage du budget. Pas de filet si
  elle ne pourrait pas agir (endormie, paralysée, tour perdu — la *Tempête* de la carte —, enfumée,
  sous la Baguette d'Os).
- **Souffle du Construit** (`souffle_du_construit: {degats, des_rouges}` — Golem Cœur-de-Forge),
  UNE fois par quête, à la place de son action : `{type: "souffle_du_construit", monstre,
  instance_id, resultats: [{cible: {personnage_id, nom}, des_rouges: [d6, d6], degats_bruts,
  degats_annules, degats, pv_body_apres, cible_tombee}]}` — tous les héros de la même salle ou du
  même couloir. Il souffle dès que deux héros au moins sont pris (le seul debout, pour un groupe
  réduit à un). Scène de table `genre: "attaque"`, un objet par héros pris.
- **Vrilles** (Scion Fleur-Pourrie). À la fin de son tour : `{type: "vrille_posee", monstre,
  instance_id, vrille: {instance_id, nom, x, y} | null}` (`null` : aucune case libre à portée) ; la
  Vrille rejoint `entites` (`revele: true`) et ne joue qu'au round suivant. Au coup fatal, il
  sacrifie une Vrille et tombe à **1 PV** : `reaction_monstre: "sacrifice_de_vrille"` sur l'action
  qui l'a frappé, plus un événement `{type: "reaction_monstre", mecanique: "sacrifice_de_vrille",
  sacrifice: {instance_id, nom, x, y}}` au journal. Son balayage est une `frappe_de_zone` qui
  atteint aussi les cases en diagonale.

**EtatGroupe** : `entites` (héros ET monstres) gagnent
`conditions: [{nom, duree}]` — la table et la manette affichent les états.
⚠ **Depuis le 2026-10-10**, une condition de HÉROS porte aussi **`effet_source`** (`string|null`) :
l'effet PRÉCIS de sa `source` (`sort:Courage`, `potion:…`), relu sur le sort ou l'objet et traduit par
le serveur (`MoteurSorts::effetLisibleDeSource()` → `MotsClesEquipement::avantages()`, ex. « +2 dé(s)
d'attaque »). « Renforcé » est la condition par défaut de TOUS les buffs (attaque, défense, relance,
déplacement doublé) : sa `description` est générique et c'est ce champ qui distingue deux lignes
« Renforcé ». La fiche l'affiche à côté de `source`.
⚠ **Depuis le 2026-10-09**, une condition de HÉROS porte aussi `description` : ce
que la condition FAIT, tiré du catalogue (`conditions.description`, un texte par
condition, seedé — « Vaporeux » et « Intangible » n'en avaient aucune, verdict
Morcar § 5). La fiche la montre sous les pastilles, sans table côté client ;
un héros `endormi`/`commande` voit son menu remplacé par un message d'état.
⚠ Quatre conditions de plus depuis les cartes officielles : *Esprit brisé*
(Choc Mental — ne bouge ni ne frappe, défend à **1 dé**), *Désigné* (Feux de
l'Effroi — **les monstres** gagnent 1 dé contre lui), *Immobilisé* (Étreinte des
Ronces — se libère par une action), et *Apeuré*, qui **plafonne** désormais
l'attaque à 1 dé au lieu de la diminuer de 1.

⚠ **`entites[].attaque_supplementaire`** (héros seulement, 2026-09-11) — signalé
en partie réelle : « j'ai pris une potion d'héroïsme après avoir attaqué mais
l'action d'attaque était grisée ». La veille, `menu.situation` avait été corrigé
pour ANNONCER le bonus ; le bouton, lui, restait grisé pour de bon, faute d'une
donnée pour le miroir client — deux moitiés d'une seule réparation. `EtatGroupe`
publie donc ce drapeau à côté de `a_agi`/`a_deplace`/`a_joue`, et
`ManetteView.creneauxDuTour` le relaie dans `{a_joue, a_deplace, a_agi,
attaque_supplementaire}` passé à `ActionTab`. `ActionTab.creneauConsomme()`
cesse de griser une option `type: "attaque"` quand il vaut vrai — miroir exact
de la garde serveur `$bonusHeroisme` (`ResolveurTour::resoudreOption()`) :
« le menu n'offre jamais ce que le résolveur refusera » vaut aussi dans
l'autre sens, un bouton grisé ne doit jamais refuser ce que le résolveur
accepterait. ⚠ **Divergence signalée, non corrigée ici** : la Réserve
arcanique / Baguette de Rappel (second sort du tour, `etat.bonus_sort_utilise`)
souffre du même défaut — ni publiée par `EtatGroupe`, ni lue par
`creneauConsomme()`, qui grise donc « Lancer un sort » après un premier sort
alors que le résolveur accepterait le second.

⚠ **`entites[].franchit_figures` N'EXISTE PLUS** (publié du 2026-09-11 au 2026-10-15). Signalé en
partie réelle : « la mobilité de combat du Rogue ne permet pas de se déplacer à travers les
ennemis » — `DeplacementSheet.vue` traitait tout monstre comme un mur, faute de savoir que CE héros
porte le talent `franchit_figures` ou le buff *Voile de Brume*. Le drapeau y avait répondu ; la
vraie réponse est venue ensuite : le serveur publie la LISTE des cases atteignables
(`se_deplacer.parametres.destinations`, voir §`se_deplacer.parametres.destinations` — la case derrière un monstre y
figure pour un Rogue, pas pour un barbare), calculée par le code même de la résolution
(`DeplacementHeros::grille()`, qui lit `MoteurSorts::mobiliteCombatDisponible()`, seul point de
passage de l'expression). Plus aucun écran ne lisait le drapeau ; une clé sans lecteur est une règle
promise et jamais tenue, elle est retirée. Le moteur, lui, lit toujours le talent et le buff à la
source. La republier exige d'abord un lecteur ET un test en jeu qui l'épingle.

⚠ **`entites[].benediction_oracle` / `malediction_oracle`** (héros seulement,
First Light FL-Q p. 6, lot C 2026-09-30) — mêmes champs sur `GET /api/moi`
(`personnages[].benediction_oracle/malediction_oracle`). Deux états DURABLES
de l'Oracle : la Bénédiction (au choix, une fois : révéler une salle derrière
une porte fermée adjacente sans l'ouvrir — `type: "oracle_salle"`, interaction
libre — OU relancer tout un jet de Défense, réaction hors tour, voir
`RELANCE_BENEDICTION_ORACLE` plus bas) et la Malédiction (jeton Mark of
Zargon ; le moteur, jamais l'IA, force une relance à la première occasion
éligible de la quête et garde le résultat le pire pour le héros — annoncé en
suffixe sur `attaque`/`attaque_monstre`, `malediction_oracle:
{degats_original, degats_relance, garde}`). Levée par `POST
/groupes/{id}/marche/lever-malediction`, voir §Phase marché.

⚠ **`entites[].en_choc`** (héros seulement, *Against the Ogre Horde* p. 9,
Hasbro, confirmée applicable à toute créature ; René, 2026-10-01, qui REVIENT
sur son arbitrage du 2026-09-06 — 0 Mind ne fait plus TOMBER, il met en CHOC).
DÉRIVÉ de `pv_mind` (`Personnage::estEnChoc()` : `pv_mind === 0` avec
`pv_mind_max > 0`), **jamais** une colonne ni une entrée de `conditions[]` —
publié pour qu'un client rechargé affiche le badge sans avoir à re-dériver la
règle, la même raison que `benediction_oracle` ci-dessus. ⚠ DISTINCT de
`tombe` : un héros en choc reste **debout** — il joue, mais `des_attaque` et
`des_defense` ci-dessus (§`entites[]` heros) publient déjà les valeurs
PLAFONNÉES (1 / 2, « armor, weapons, and artifacts do not increase the dice
while a hero is at 0 Mind Points ») plutôt que les colonnes brutes, et le
déplacement du tour (`deplacement.de_annule` / `de_annule_par`, voir
§Déplacement) peut valoir `"État de choc"` — composé avec l'Armure de plates
si les deux s'appliquent (`"Armure de plates + État de choc"`), parce que le
choc touche **toute** créature, y compris le Chevalier que le seul malus
d'armure exempte. Un buff de SORT (`bonus_des_attaque`/`bonus_des_defense`)
continue de s'ajouter par-dessus le plafond — « can be temporarily increased
by some spells » — jamais un objet ou une potion.

## Modèle de session : Narrateur (table) vs Joueur (compte)

Deux rôles d'entrée distincts (doc 11 §7).

### Narrateur / table — sans compte, par code
La table « tient » la partie en ligne. Pas de compte : on saisit le **code du
groupe**.

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| POST | /api/table | {code} | ouvre une SESSION DE TABLE (cookie) pour ce groupe ; 404 si code inconnu. Réponse : {groupe: EtatGroupe} |
| POST | /api/table/ping | — | heartbeat : rafraîchit « table active » (cache `table:active:{groupe_id}`, TTL 30 s). À envoyer toutes les ~15 s |
| POST | /api/table/quitter | — | ferme la session de table |

**Narrateur actif** = `Cache::has('table:active:{groupe_id}')` (heartbeat frais).
C'est la condition pour qu'une partie soit jouable/reprenable.

### Joueur — compte + roster
| Méthode | Route | Corps | Effet |
|---|---|---|---|
| POST | /api/inscription | {pseudo, identifiant} | crée le compte et connecte ; 422 si identifiant pris (sans mot de passe) |
| POST | /api/connexion | {identifiant} | (existant) — nom seul |
| GET | /api/moi | — | {joueur, personnages: [...]} — chaque perso : `disponible` (pas de groupe), et si engagé `groupe: {identifiant, nom, phase, narrateur_actif}` ; `visite_hopekins: {quete_id, lieux: [{cle, libelle, effet, disponible, motif}]}\|null` (le choix de lieu de Hopekins Rest à ce tour — 2026-10-16, voir §Faveurs, « Choix au hub ») ; `faveurs: [{cle, libelle, effet}]` (faveurs de Hopekins Rest, 2026-10-08 — `FaveursHopekins::publier()` ; *Weapon Expert* y ajoute `specialite` et, au hub tant que le type n'est pas choisi, `choix` ; *Arcane Library* `repertoire` et `choix` ; *Mercenary Guild* `recrutement_offert` — 2026-10-15) ; `attribut_body/attribut_mind/des_attaque/des_defense` (fiche perso, invariants hors quête) ; `equipement: {armes: [{inventaire_id, nom, emplacement, bouclier, retirable}…], casque: {…, retirable}, armure: {…, retirable}, talisman: {inventaire_id, nom, retirable}\|null, sac: [{inventaire_id, nom, categorie, rarete, quantite, equipable}], capacite, occupation, maitrises: [tag…]}` (chaque pièce équipée porte son `inventaire_id` pour déséquiper ; **`retirable: bool`** (2026-10-29) est la décision du serveur — `false` pour une pièce INAMOVIBLE portée (malédiction du Talisman du Savoir maudit, `MotsClesEquipement::INAMOVIBLE`) : la manette n'affiche pas « Déséquiper » ; `equipable` = objet du sac montable dans un slot — voir §Équipement) |
| POST | /api/personnages | {nom, classe, elements?} | crée un perso du roster (libre) |
| POST | /api/groupes | {nom, theme, longueur, ton?, personnage_id, bestiaire_boites?} | crée un groupe DEPUIS un perso LIBRE du joueur (le perso le rejoint comme fondateur) ; 422 si perso déjà engagé ; `bestiaire_boites` absent/`null` = automatique, liste (vide comprise) = manuel — voir §Bestiaire automatique ou manuel |
| POST | /api/groupes/{identifiant}/joueurs | {personnage_id} | rejoint par code avec un perso libre (existant, + accepte {nom,classe}) |

Le `personnages[].groupe.narrateur_actif` (bool) pilote le bouton « Reprendre »
côté joueur : on ne peut reprendre que si une table est active sur le groupe.

### Statut « prêt » et démarrage de quête (au hub)
Une nouvelle quête démarre quand **TOUS les joueurs membres sont prêts** ET
qu'un **narrateur est actif** (remplace le démarrage manuel par la table).

| Méthode | Route | Corps | Effet |
|---|---|---|---|
| POST | /api/groupes/{identifiant}/pret | {personnage_id, pret} | (dé)marque un perso prêt (cache `partie:pret:{groupe_id}`) ; si tous les membres actifs sont prêts ET narrateur actif → **démarre la quête** (DemarreurQuete) et réinitialise les statuts. ⚠ **422 si CE joueur a un panier de marché non vide et non confirmé** — l'application du marché est atomique, donc rien n'est débité, mais ses achats se perdraient au départ (constaté en partie réelle, 2026-08-17). On refuse à ce joueur seul, jamais au groupe : bloquer le départ pour tous referait le piège du vote de sortie, où un joueur distrait enferme les autres. **Même patron, 2026-10-15** : 422 `pret` tant que le **compagnon animal offert** est ouvert (groupe de moins de 4 héros, avant la 1re quête — un seul geste d'un seul joueur, prendre ou refuser, lève le refus pour tous) et tant que CE héros porte *Weapon Expert* sans type d'arme choisi. Le démarrage de quête referme la phase de marché **explicitement** (`marche_ferme_par_quete` au journal + `.marche.finalise`), au lieu de la laisser expirer en silence. **Campagne GAGNÉE (2026-10-16)** : 422 `pret` « La campagne est gagnée (boss final vaincu) : aucune nouvelle quête ne peut démarrer. Clôturez la campagne. » pour tout `pret: true`, refusé AVANT l'écriture du cache (aucun `.prets.maj`, rien ne reste en attente) ; `pret: false` reste permis. Même motif que `DemarreurQuete::refusDeDepart()`. |
| POST | /api/groupes/{identifiant}/quetes | — | démarrage MANUEL (bouton « Lancer la quête » de la table) — autorisation **membre OU table** (le narrateur sans compte peut lancer). Sans ça la table prenait un 401 → faux « session expirée » → redirection vers le login joueur. **Campagne GAGNÉE (2026-10-16)** : 422 `groupe` (même motif que `/pret`) — `DemarreurQuete::demarrer()` le lève, donc aucune quête 4 (`boss_final` par défaut de `JalonsCampagne`) ne part, ni pour le membre ni pour la table. |

> Un 401 sur l'écran **narrateur/table** ne renvoie PAS au login joueur : la
> table se rouvre par **code** (`/narrateur`), pas par compte (App.vue).

`EtatGroupe.groupe` gagne `narrateur_actif` (bool) et, au hub, `prets:
[{personnage_id, pret}]` pour l'affichage. Broadcast `.prets.maj` ({prets})
sur changement. (Le `POST /quetes` direct reste pour les tests/outillage.)

### Autorisations
Les routes de LECTURE/jeu d'un groupe (`/etat`, `/snapshots`, broadcasting
des canaux `groupe.{identifiant}`) acceptent **soit** un joueur membre (au moins
un perso actif), **soit** la session de table de ce groupe. Les actions de
joueur (choix, panier, vote, prêt…) exigent un joueur membre.

## Paramètres globaux (réglages serveur — écran de Narrateur/table)

Panneau **Réglages**, ouvert depuis la table (`/table/:groupe`) et depuis
l'écran de saisie du code (`/narrateur`, **avant même l'ouverture d'une
table**) : pilote en direct ce qui, avant, exigeait d'éditer `.env` puis de
recréer les conteneurs (fournisseur/modèle IA), ou n'était pas exposé du tout
(RAG, synthèse vocale IA, illustrations, voix du narrateur, équilibrage des
rencontres). Portée **GLOBALE** (tout le serveur, PAS par groupe/table) —
même comportement que `LLM_PROVIDER` aujourd'hui, rendu éditable en direct.

| Méthode | Route | Corps | Réponse |
|---|---|---|---|
| GET | /api/parametres | — | **PUBLIC** — **ParametresIA** (voir ci-dessous). Accessible sans compte ni session de table, depuis /narrateur (avant même l'ouverture d'une table) et /table/:groupe. |
| PUT | /api/parametres | ParametresIA éditable, mise à jour PARTIELLE (voir plus bas) | **PUBLIC** — **ParametresIA** à jour |
| POST | /api/parametres/test | {fournisseur: "anthropic"\|"gemini", modele?} | **PUBLIC** — test de connectivité RÉEL du fournisseur : un mini-appel LLM synchrone (timeout court) avec le `modele` fourni (celui du formulaire, même non enregistré — c'est ce qu'on veut valider) sinon la chaîne surcharge → défaut. Réponse 200 : `{ok: true, fournisseur, modele, duree_ms, extrait}` ou `{ok: false, fournisseur, modele, duree_ms, erreur}`. 422 si fournisseur inconnu ou sans clé serveur. Vise le fournisseur PRÉCIS (jamais le repli croisé) et ne touche PAS `statut_ia` (qui reflète les appels du JEU, pas les tests manuels). |
| POST | /api/parametres/test-voix | {voix?} | **PUBLIC** — écoute d'une voix de NARRATEUR Gemini : synthétise une phrase d'exemple FIXE avec la `voix` demandée (celle du formulaire, même non enregistrée), sinon surcharge → défaut config. **Cache par voix** (`public/audio/narration/test/{voix}.wav`, gitignoré) : réécouter la même voix ne consomme pas le quota TTS. Réponse : `{ok: true, voix, url}` (le panneau joue `url`) ou `{ok: false, voix, erreur}` ; 422 si `GEMINI_API_KEY` absente. La voix du NAVIGATEUR se teste côté client (Web Speech local, débit/volume réglés) — aucun endpoint. |

**PUBLIC** : aucune autorisation, ni compte joueur ni session de table —
exactement le même statut que `GET /api/guide`. Nécessaire pour que le bouton
Réglages fonctionne depuis `/narrateur` avant même la saisie d'un code, à un
moment où `session()->get('table_groupe')` est forcément vide. Le modèle de
confiance reste celui d'un LAN entre amis sans mot de passe narrateur (aucune
clé API n'est jamais renvoyée par `GET`, seulement leur présence/absence).

`PUT` accepte une mise à jour **PARTIELLE** : seuls les champs présents dans
le corps sont modifiés (le panneau actuel envoie tout d'un bloc via son
unique bouton « Enregistrer », mais le contrat n'impose pas de corps
complet). Un champ modèle/voix envoyé en chaîne vide remet la surcharge à
`null` (retour au défaut `.env`/`config`). `llm_provider` choisi sans clé API
serveur correspondante → 422.

**ParametresIA** :
```json
{
  "llm_provider": "anthropic",
  "fournisseurs_disponibles": ["anthropic", "gemini"],
  "modele_anthropic": null, "modele_anthropic_defaut": "claude-sonnet-4-6",
  "modele_gemini": null, "modele_gemini_defaut": "gemini-3.1-flash-lite",
  "rag_actif": true,
  "voix_dynamique_active": false,
  "bible_semantique": "voyage",
  "statut_ia": {"etat": "nominal", "fournisseur": "anthropic", "a": "2026-07-23T10:00:00+00:00"},
  "consommation_ia": {
    "tokens_entree": 128430, "tokens_sortie": 41207, "tokens_cache": 0,
    "appels": 312, "appels_retries": 18, "nb_quetes_mesurees": 6,
    "moyenne_par_quete": {"appels": 2.1, "tokens_entree": 21405.0, "tokens_sortie": 6867.8},
    "depuis": "2026-08-18T09:00:00+00:00"
  },
  "images_actif": true,
  "narration_voix": null, "narration_voix_defaut": "Iapetus",
  "narration_voix_options": ["Puck", "Fenrir", "Charon", "Orus", "Iapetus"],
  "rencontres": {"forts_par_quete": 1, "forts_escalade_arc": 2, "seuil_cout_fort": 3, "boss_pv_adaptatif": true, "taille_reference": 4},
  "rencontres_defaut": {"forts_par_quete": 1, "forts_escalade_arc": 2, "seuil_cout_fort": 3, "boss_pv_adaptatif": true, "taille_reference": 4}
}
```

Sépare l'éditable du calculé : `modele_anthropic`/`modele_gemini`/
`narration_voix` portent la **surcharge actuelle** (`null` = suit le défaut),
leurs pendants `_defaut` la valeur `.env`/`config` (placeholders côté
formulaire) ; `llm_provider` est en revanche la **valeur effective**
(surcharge sinon `.env`) ; `rencontres` regroupe les 5 valeurs **effectives**
(`surcharge ?? défaut`), `rencontres_defaut` le même sous-objet en défauts
seuls. `fournisseurs_disponibles` et `bible_semantique` sont calculés depuis
les clés serveur présentes — jamais éditables (voir plus bas).

`statut_ia` (lecture seule) reflète le **repli automatique inter-fournisseurs
à l'exécution** : si l'appel au fournisseur PRINCIPAL échoue vraiment (panne
API, clé révoquée…), une seule retentative avec l'AUTRE fournisseur (s'il a
une clé) avant d'abandonner à l'IA (repli menu/narration générique — le jeu
reste jouable). Distinct de `llm_provider` (qui reste la PRÉFÉRENCE choisie,
pas forcément ce qui a effectivement répondu au dernier appel) :
`{etat: "nominal"|"repli"|"indisponible"|"inconnu", fournisseur?, depuis?,
raison?, a?}` — `inconnu` = aucun appel IA depuis le dernier redémarrage du
cache. Alimenté par tous les jobs IA (conteneur `queue`), lu par la table/le
narrateur (conteneur `app`) : partagé via le cache (`CACHE_STORE=database`).

`consommation_ia` (lecture seule) est la TÉLÉMÉTRIE de consommation LLM
(`App\Agent\TraceurConsommation`, table `consommation_ia`) — absente jusqu'ici,
elle permet de VÉRIFIER dans la durée le gain du lot « récits pré-générés »
(~145 appels/quête → 2) plutôt que de l'espérer. Une ligne en base = UNE
réponse HTTP réellement facturée par un fournisseur (jamais un skill
complet) : les retries (`Skill::MAX_RETRIES`, jusqu'à 3 appels facturés pour
une seule sortie) et le failover croisé (`ClientLLMAvecRepli`, qui rejoue
l'appel COMPLET chez l'AUTRE fournisseur) sont donc comptés — c'est
`appels_retries` (appels dont `tentative` > 1). `tokens_cache` est la lecture
de cache du fournisseur quand il la distingue (`cache_read_input_tokens`
Anthropic, `cachedContentTokenCount` Gemini), 0 sinon. `moyenne_par_quete`
divise les totaux par `nb_quetes_mesurees` (les quêtes ENCORE en base) — un
ratio VIVANT sur les campagnes actuellement ouvertes, pas un historique exact
toutes campagnes confondues : `consommation_ia` (la table) est volontairement
SANS clé étrangère sur `groupe_id` (contrairement à `evenements`/`snapshots`)
et survit donc à la clôture/purge d'une campagne, alors que ses quêtes, elles,
sont purgées avec elle. `depuis` est la date du plus ancien enregistrement
(`null` table vide). Un appel de test (`POST /api/parametres/test`) est
compté avec `groupe_id` NULL, étiqueté `skill: "test_connectivite"`.

Portée et persistance : **IA, illustrations, voix du narrateur et
équilibrage des rencontres** sont persistés en BASE (table `parametres`,
ligne unique — singleton), globaux au serveur, appliqués **au prochain
job/quête** (`ClientLLM`/`Embeddings` sont résolus à CHAQUE job — pas de
redémarrage de conteneur nécessaire). L'**audio** (volume/coupure voix +
musique, débit de la voix, **choix de la voix Web Speech** parmi celles du
navigateur — francophones d'abord, `voiceURI` persisté, repli automatique
sur la première française si la voix choisie disparaît —, et « narration par
la voix du navigateur » — la NARRATION, textes IA comme répliques
pré-enregistrées du même narrateur, est lue par Web Speech au lieu de la
voix Gemini générée ; les barks de monstres gardent leurs fichiers audio)
est une préférence de **l'appareil qui tient la table**, donc volontairement
PAS ici : persistée côté client en `localStorage`, jamais envoyée au serveur. Aucune rediffusion temps réel de
`parametres` : un second narrateur ne verra un changement qu'en rouvrant le
panneau (acceptable, un seul narrateur actif par table à la fois).

Les réglages `rencontres_*` ne s'appliquent qu'à la **prochaine quête
lancée** (`DemarreurQuete::demarrer`) — aucun recalcul rétroactif d'une quête
déjà en cours (les monstres déjà spawnés ne bougent pas). `narration_voix`
n'affecte immédiatement que la narration IA **dynamique** (synthétisée au
vol) ; les répliques scriptées déjà pré-générées
(`public/audio/narration/{cle}/{i}.wav`) gardent l'ancienne voix jusqu'à
relancer manuellement `php artisan narration:generer`. Le fournisseur
d'**embeddings** (Voyage vs repli lexical, `bible_semantique`) reste
volontairement non éditable : les deux ont des dimensions vectorielles
différentes, en changer casserait la collection Qdrant existante.

## Système (état des services — René, 2026-10-02)

Page **Système** (`/systeme`), liée depuis l'écran Narrateur et depuis le
panneau Réglages : « voir l'état des services externes, s'il y a toujours du
crédit disponible et que le service fonctionne ». **PUBLIC**, exactement
comme `/api/parametres` et `/api/guide` — aucune autorisation, aucune clé API
jamais renvoyée.

⚠ **Aucun fournisseur (Anthropic, Gemini, Voyage) n'expose le crédit prépayé
restant** — vérifié dans leur documentation officielle (2026-10-02) : pas
d'endpoint de solde ; l'API Admin d'Anthropic (coûts historiques) exige une
clé admin distincte, hors de portée d'un compte individuel, et ne donnerait de
toute façon qu'un historique de coûts, jamais un solde. Le `credit` de chaque
service est donc toujours une **INFÉRENCE**, jamais une lecture — construite
depuis (1) la classification de l'issue du **dernier appel réel** au service
(`App\Agent\SanteServices`), (2) un **test payant explicite** que le joueur
déclenche lui-même (`POST /api/systeme/tester`), (3) notre propre télémétrie
de tokens (`consommation_ia`). Chaque verdict porte son `explication` en
toutes lettres — jamais maquillé en certitude (même hard rule que « le serveur
publie la décision » : c'est aussi vrai d'un aveu d'incertitude).

| Méthode | Route | Corps | Réponse |
|---|---|---|---|
| GET | /api/systeme | — | **PUBLIC** — **EtatSysteme** (voir ci-dessous). Sondes automatiques GRATUITES, mises en cache **~60 s** côté serveur (page ouverte + rafraîchie toutes les 30 s par le front sans marteler les fournisseurs). |
| POST | /api/systeme/tester | {service: "anthropic"\|"gemini_texte"\|"gemini_tts"\|"gemini_image"\|"voyage"} | **PUBLIC** — test de connectivité **RÉEL et PAYANT** (quelques jetons), un service à la fois, déclenché explicitement par le joueur (jamais automatique). Réponse 200 : `{ok: true, service, duree_ms, extrait}` ou `{ok: false, service, duree_ms, erreur}`. **422** pour `gemini_tts`/`gemini_image` : aucun appel bon marché n'existe pour une simple vérification côté TTS (quota ~100 requêtes/jour partagé par toute la table — utiliser « Écouter » dans Réglages, déjà mis en cache) ni côté image ; **422** aussi si le fournisseur demandé n'a pas de clé serveur. Le résultat retague l'entrée `SanteServices` du service en `source: "test"` plutôt que `"dernier_appel"`. |

**EtatSysteme** :
```json
{
  "genere_a": "2026-10-02T10:00:00+00:00",
  "services": [
    {
      "id": "anthropic", "libelle": "Anthropic (Claude)", "famille": "externe",
      "etat": "ok", "detail": "Clé valide, API joignable (sonde gratuite GET /v1/models — ne mesure pas le crédit).",
      "latence_ms": 180,
      "derniere_reussite": "2026-10-02T09:58:00+00:00",
      "dernier_echec": null,
      "credit": {"etat": "ok", "source": "dernier_appel", "explication": "Dernier appel réel réussi — aucun signal d'épuisement. Aucun fournisseur n'expose de solde réel : vérifiez la console pour le crédit exact."},
      "console_url": "https://console.anthropic.com/settings/billing"
    }
  ],
  "consommation": { "...": "ConsommationIa::agregat() — voir §Paramètres globaux" },
  "avertissements": ["Worker « queue » : exécute un code plus ancien que le code actuel — redémarrer : docker compose restart queue queue-jeu."]
}
```

Chaque entrée de `services` :

- `id` : `anthropic` · `gemini_texte` · `gemini_tts` · `gemini_image` · `voyage`
  · `qdrant` · `mariadb` · `reverb` · `queue_queue` · `queue_queue-jeu` ·
  `backups`. `famille` : `externe` (les 5 premiers) ou `interne` (les 6 derniers).
- `etat` : `ok` · `degrade` · `panne` · `non_configure` · `inconnu`. **Décidé
  côté serveur** (hard rule) : le front affiche le badge, il ne recalcule
  jamais le verdict depuis `credit`/`dernier_echec`. `non_configure` ≠ `panne`
  — jouer sans clé API est un mode **supporté** (narration scriptée, pas de
  RAG, icônes à la place des illustrations), phrasé neutre, jamais en rouge
  alarmant.
- `detail` : une phrase humaine en français — jamais un code d'erreur brut.
- `credit.etat` : `ok` · `epuise` · `quota_atteint` · `inconnu`. `credit.source` :
  `dernier_appel` (un appel de JEU a tranché), `test` (le joueur a cliqué
  « Tester »), ou `aucune` (rien d'observé depuis le dernier redémarrage du
  cache). Un crédit `epuise` fait passer l'`etat` du service à `panne` même
  si la sonde gratuite de connectivité répond — la sonde ne consomme pas de
  crédit, elle ne peut donc jamais le mesurer elle-même.
- `dernier_echec.message` est **tronqué (300 car.) et ne contient jamais la
  clé API** — les clients l'envoient en en-tête, jamais dans le corps, donc
  aucun corps d'erreur fournisseur ne peut la reproduire ; de toute façon
  jamais recopiée telle quelle sans être passée par la classification.
- Services internes (`qdrant`/`mariadb`/`reverb`/`queue_*`/`backups`) :
  `credit` vaut systématiquement `{etat: "inconnu", source: "aucune",
  explication: "Service interne, sans notion de crédit."}` — présent pour que
  le front n'ait pas de cas particulier à coder, jamais affiché comme un
  manque.

**Classification de l'issue d'un appel** (`App\Agent\SanteServices::classer()`)
— catégories : `credit_epuise` · `quota_atteint` (quota JOURNALIER — Gemini
`RESOURCE_EXHAUSTED` avec une métrique de quota « par jour », ou un 429 sans
métrique identifiable) · `limite_debit` (429 transitoire) · `cle_invalide`
(401/403, `API_KEY_INVALID`) · `indisponible` (5xx/529/réseau/timeout) ·
`autre`. **Seule la forme Anthropic est un contrat fournisseur sourcé**
(`error.type` explicite, doc officielle) : la distinction quota-journalier vs
débit-transitoire chez Gemini (tous deux des 429) est une **heuristique**, pas
une garantie Google — documentée comme telle dans le code, avec repli sur
`limite_debit` (le cas le plus fréquent) quand la métrique n'est pas
identifiable.

**Détection du worker qui exécute un code périmé** (`queue_queue` /
`queue_queue-jeu`) — le défaut qui a figé un playtest entier le 2026-08-05
(CLAUDE.md §Commands) : `queue`/`queue-jeu` chargent les classes PHP une
seule fois au démarrage, donc une modification de code sans redémarrage les
laisse tourner contre un schéma/comportement qu'ils ne connaissent pas, sans
qu'aucune erreur ne le signale. Chaque worker publie, au plus une fois par
minute (`Illuminate\Queue\Events\Looping`, `App\Agent\SanteFileAttente`), un
battement `{queue, pid, demarre_a, version_code, vu_a}` où `version_code` est
la mtime la plus récente sous `app/` + `config/`, figée UNE FOIS à son
démarrage. Le contrôleur recalcule la même empreinte à CHAQUE requête (le
conteneur `app`, lui, relit le code en direct) et compare : une différence
affiche « Redémarrer queue / queue-jeu : ils exécutent l'ancien code », une
absence de battement depuis plus de 5 min affiche « aucun worker vu depuis
N min ».

**Sauvegardes** : plus récent dossier sous `backups/` (vu depuis le conteneur
`app`, bind-monté — le même chemin que `./image-tools/sauvegarder.sh` écrit
depuis l'hôte) ; `degrade` au-delà de 7 jours, `panne` si le dossier existe
mais est vide, `inconnu` avec une phrase explicite si `backups/` n'est pas
visible depuis ce conteneur — jamais de donnée inventée (No demo mode).

`consommation` réutilise tel quel `ConsommationIa::agregat()` (voir
§Paramètres globaux ci-dessus) — **tokens uniquement, jamais de prix en
dollars** : le projet ne détient aucune grille tarifaire sourcée pour les
trois fournisseurs, et inventer un prix violerait la hard rule « ne jamais
seeder une valeur que les sources ne donnent pas ».

`avertissements` est une liste de phrases prêtes à afficher en bandeau,
calculée depuis `services` (un service en `panne`, ou un crédit `epuise` sur
un service par ailleurs joignable) — encore une décision prise côté serveur,
pas recalculée par le front depuis la liste des services.

### Monstre à phases — trois champs ajoutés à TOUTE action qui blesse un monstre (chantier transverse 2026-10-04)

**Contrat ajouté avant le payload**, comme la hard rule l'exige. Un monstre
« à phases » (*Against the Ogre Horde* p. 6 : « adopt new statistics […]
still considered the same monster ») n'est pas tué à 0 Body : il adopte la
forme suivante. `MoteurDegats::infligerAMonstre()` — le point de passage
UNIQUE par lequel un monstre peut mourir, quel que soit le chemin de dégâts
(attaque de héros, sort, allié, reflet de sort d'un monstre sur un autre, Eau
bénite) — publie la DÉCISION déjà prise, jamais les ingrédients : trois
champs s'ajoutent au payload de **toute** action qui blesse un monstre
(`attaque`, `attaque_allie`, `sort`, `sort_dread`, `braise`, `degat_differe`,
`frapper_entre_monstres`…), toujours présents (même `null`/`false`), comme
`cible_vaincue` à côté d'eux :

- **`changement_phase`** : `null`, ou `{avant, apres, stats, sorts_termines, flamme?, deplacement?}` — `avant` : le nom que
  l'ÉCRAN montrait (`nomAffiche()`, habillage compris) ; `apres` : le `nom_base` de la
  forme adoptée si l'instance est habillée (son nom d'habillage ne change pas), sinon son
  nom affiché (le nom de catalogue de la nouvelle forme, ★ compris). Depuis
  le 2026-10-10, **`stats`** `{avant: {attaque, defense}, apres: {attaque, defense,
  pv_body, pv_body_max}}`. ⚠ Jamais publié en avance : le client ne connaît la forme
  suivante qu'au moment où elle vient de jouer. La règle de table « Zargon ne révèle pas
  le second jeu de statistiques » (Ogre Horde p. 6) ne tient plus ici : les dés se
  montrent à chaque jet, et le verdict Jungle a trouvé muet que l'attaque de Gruulob passe
  de 3 à 4 dés (la scène de table, elle, ne dit toujours que la nouvelle forme). Rendu : une ligne de journal (`ton: "info"`)
  et une scène de table dédiée (`genre: "transformation"`), au-dessus de
  n'importe quel type d'action — jamais une spécificité par type, le même
  patron que les pièges imbriqués (`declenchement`/`pieges_declenches`).
  **`sorts_termines`** (liste de libellés, `[]` hors pioche) : les sorts actifs sur la créature
  qui cessent AVEC sa forme (« Any spell active on Qwindrak ends ») ; la ligne de journal
  le dit (« Les sorts actifs sur lui cessent : … »). Seule la PIOCHE de Qwindrak
  (`synchroformes`, voir `docs/regles/bestiaire-et-rencontres.md`) en produit : la chaîne des
  phases (Gretzl, Gruzbella…) GARDE ses sorts.
  **`flamme`** — absent sauf à l'arrivée du Dragon de Qwindrak : `{monstre, instance_id,
  resultats: [{cible: {personnage_id, nom}, des_rouges: [d6], degats, pv_body_apres,
  cible_tombee}]}`. La flamme du Dread : chaque héros DEBOUT DANS LA MÊME SALLE lance un dé rouge,
  1 à 3 lui fait perdre 1 Body (`App\Partie\MoteurSynchroformes::flammeALArrivee()`). Rendue par une
  seconde scène de table `genre: "attaque"` (« X — La flamme du Dread », un objet par héros, avec
  son dé : « dé 2 — −1 PV ») et par une ligne de journal par héros (« Albrecht : dé 2, −1 PV. »).
  **`deplacement`** (2026-10-31, « Continue avec les correctifs ») — absent quand la nouvelle forme TIENT sur l'ancre
  de la figure, ce qui est toujours le cas d'une mue de même emprise (Gruzbella 1×2 → 1×2, Spawn of the Pit 1×1 → 1×1,
  Demonspider → Demonape). Sinon `{de: {x, y}, vers: {x, y}}` : Gretzl (1×1) devient Demonspider (1×2) contre un mur, et la
  case d'ancre d'origine ne peut pas la loger. La figure se pose sur l'ancre la plus proche où toute son emprise tient
  (`App\Partie\MoteurSynchroformes::ancrer()`, le point de passage unique que partage la pioche de Qwindrak) : distance de
  Tchebychev depuis l'ancre d'origine, départage par ordre de lecture (y puis x) ; jamais sur une figure, une roche ou un
  terrain interdit à l'arrêt ; jamais dans une salle non découverte (un couloir compte comme découvert, `Salles::decouverte()`).
  Rendu : la ligne de journal « Faute de place sur sa case, X se pose sur les cases libres les plus proches. » et le
  sous-titre de la scène de transformation (« … et se pose plus loin faute de place »). La position publiée est celle de
  `EtatGroupe::monstres()`, déjà à jour dans le même payload.
  **Aucune place** (aucune ancre de ce genre sur la carte découverte) : la forme n'est PAS prise, `changement_phase` vaut
  `null`, et la figure tombe par la mort ordinaire (`vaincu: true`). Jamais deux figures sur une même case. La pioche de
  Qwindrak a déjà avancé d'une forme dans ce cas : la figure est morte, la suite n'est jamais jouée.
  ⚠ La PIOCHE elle-même (les formes restantes, `instances_monstres.formes_a_venir`) n'est JAMAIS
  publiée : seule la forme COURANTE l'est (`EtatGroupe::monstres()` : nom, `nom_base`, emprise,
  position). Le client ne sait pas quelle forme vient après celle qui joue.
- **`reaction_monstre`** : `null`, ou le nom de la mécanique réactive à usage
  unique qui vient de jouer (`"ignore_degats_attaque"` — Resilience/Demon
  Wings, `"increvable_une_fois"` — Sir Ragnar). Consomme le coup entier (le
  monstre ne subit RIEN) sans changer de phase ni mourir. `"sacrifice_de_vrille"`
  (Scion Fleur-Pourrie) n'est PAS à usage unique : chaque coup fatal qui trouve
  une Vrille la brûle, et le monstre reste à 1 PV.
- **`reddition_monstre`** : `null`, ou `{or}` — une dernière phase qui porte
  `recompense_reddition` (Gruzbella, vaincue elle s'incline et paie plutôt
  que de mourir) crédite le groupe et le dit, plutôt que de laisser
  `cible_vaincue: true` se lire comme une mort ordinaire.

Rendu identique manette/table, **sans aucun nouveau code front** : `info`
est un `ton` déjà stylé (`ActionTab.vue`, `ICONE_JOURNAL`), et une scène de
table sans `genre` connu retombe sur l'icône par défaut (`SceneEvenement.vue`,
`ICONE_GENRE[...] ?? 'bolt'`) — ajouter une forme de scène ne demande donc
pas de toucher l'icône tant qu'une entrée dédiée n'est pas jugée utile.

### Le MJ réagit au sort d'un héros — `sort_annule`, `sort_renvoye`, `reactions_mj` (René, 2026-10-15)

**Contrat ajouté avant le payload.** Quatre cartes du MJ se jouent *pendant le tour d'un
héros*, sur le sort qu'il vient de lancer : *Dispel* de Gretzl, *Dispel* et *Mirror Magic* de
Sinestra (le sort de Dread du même nom), *Break* de Gruzbella. `MoteurReactions` ne parlait
qu'aux héros (offre sur canal privé, réponse d'un téléphone) ; ici le MJ réagit **sans joueur
à consulter** — la résolution est synchrone, dans la requête du héros qui lance, et c'est le
**moteur** qui décide (`App\Partie\ReactionsMj`, appelée par `ResolveurTour::lancerSort()`,
le point commun du sort connu et du parchemin). Aucune route, aucune offre : ce n'est pas une
réaction de héros (`POST /reaction` n'est pas concerné).

Trois champs s'ajoutent au payload de l'action `sort` / `parchemin`, **absents** quand rien n'a
réagi (aucun client existant n'est touché) :

- **`sort_annule`** : `true` — le sort a été lancé (donc épuisé : un sort connu passe à
  `disponible: false`, un parchemin est consommé, l'action du héros est dépensée) puis annulé.
  Le payload ne porte alors ni dégâts ni condition : seulement la `cible` visée quand le sort
  n'en avait qu'une, et `reactions_mj`.
- **`sort_renvoye`** : `true` — *Mirror Magic* : le sort visait le lanceur du MJ et retombe sur
  le héros. Le payload porte l'effet **sur le héros** (`cible` = le héros, `tir_ami: true`,
  `degats`, `cible_tombee`, `condition`… les mêmes champs qu'un tir sur un compagnon).
- **`reactions_mj`** : liste (ordre de jeu) de décisions, chacune
  `{issue, mecanique, par: {instance_id, nom}, carte, jet?, conditions_levees?}` :
  - `issue` : `"annule"` · `"renvoie"` · `"resiste"` (*Dispel* tentée, le héros l'emporte ou
    égale : le sort part quand même, avec son effet normal) · `"rompu"` (*Break* : le sort a
    pris, puis ses effets sont levés — `effet_applique` repasse alors à `false` et
    `rompu_par_mj: true` s'ajoute, la vérité du payload étant « en vigueur une fois le sort
    lancé »).
  - `mecanique` : `"annule_sort_ciblant"` (capacité de Gretzl) · `"rompt_sort_actif"`
    (capacité de Gruzbella) · `"dissipe"` · `"renvoie"` (les deux sorts de Dread).
    Vocabulaire fermé : `MotsClesReactionMj::CAPACITES` et `MotsClesSortDread::MECANIQUES`.
  - `par` : le monstre qui réagit (`nomAffiche()`, habillage compris).
  - `carte` : le sort de Dread joué (`"Dissipation"`, `"Magie Miroir"`), `null` pour une
    capacité de monstre.
  - `jet` (*Dissipation* seulement) : `{lanceur, heros}`, chacun
    `{mind, des: [faces], de, total}` — Mind (la **jauge** `pv_mind`) + 1 dé rouge de chaque
    côté, le MJ lance **d'abord** ; le plus haut total annule, l'égalité profite au héros.
  - `conditions_levees` (*Break*) : `[{cle, libelle}]` — le mot de chaque état est décidé côté
    serveur (`MoteurSorts::libelleConditionMonstre()`).

**Politique du moteur** (aucune carte ne dit quand Zargon réagit) : seul un sort lancé
*contre* le camp du MJ appelle une réaction (il prend un monstre pour cible — figure choisie,
zone ou rayon) ; ordre : la capacité du monstre visé, puis *Mirror Magic* (cible UNIQUE
seulement), puis *Dispel* — une seule tentative par sort. Un lanceur non visé ne dissipe que ce
qu'il voit, et ni endormi, ni paralysé, ni passé aux ordres des héros. Une capacité se dépense
pour la rencontre (`capacites_reactives_utilisees`, colonne portée par le snapshot) ; un sort de
Dread coûte **un usage** du budget du lanceur, même quand le jet échoue.

Rendu, **sans nouveau code front** : le fil (`JournalCombat::lignesSortAvecReactionsMj()`,
tons `echec`/`succes`/`subit`/`pare` déjà stylés) et, pour la table, une scène `genre:
"reaction"` par décision à la suite de celle du sort (`SceneDeTable::reactionMj()`). Le rejeu
relit le même payload : la ligne est identique en direct et à la reconnexion.

## Jungles of Delthrak — le butin (lot A, 2026-10-09)

Source : livret F9907 p. 50 (« Treasure and Artifact Reference », page 26 du PDF) et p. 2
(« Alchemist's Shop »), relus à l'image. Tout n'apparaît que sous le thème `jungles_delthrak`
(`objets.boite`). **Migration additive** `2026_10_09_110000_delthrak_butin` : `objets.categorie`
gagne `tresor`, `inventaire.quetes_avant_reveil`, `groupe_mercenaires.invoque_par_objet_id`.

**Catalogue** (`GET /api/guide`, `/moi`, marché — rien ne change de forme) : 5 artefacts
`rarete: unique` (*Diadème de braise forgée* — slot `casque`, donc « pas avec le casque » ;
*Brassards du Sauvage* — slot `armure` ; *Brassard du Garde-Crocs* et *Ceinture de Puissance* —
slot `talisman` ; *Le Crâne de Saphir* — arme, `portee: distance`), 2 trésors `categorie: tresor`
(*Cœur d'émeraude de Delthrak* 75 po, *Relique naine ancienne* 50 po), 3 potions (*sang de serpent*
50 po, *sagesse ancienne* 400 po, *Élixir de pas d'araignée* 100 po). La *Potion of Healing*
(500 po) est la *Potion de guérison* existante. Les artefacts viennent du coffre de la quête, les
deux trésors du deck de fouille (`issue: objet`), les potions de l'étal.

**Le marché ne filtre PAS par `objets.boite`** (René, 2026-10-09 : « tout vendre partout ») :
toute pièce achetable de toutes les boîtes est en rayon, quel que soit le thème. Un `tresor`
n'est jamais à l'étal. **Revente** (`PhaseMarche::reventePour()`,
seul point de passage) : `effet.valeur_marchande` si présent (valeur ENTIÈRE, `inventaire[].revente`
et `paniers[].ventes[].prix_revente`), sinon 50 %.

**Nouveaux mots-clés d'`effet`** (`MotsClesEquipement`, tous lus) : `franchit_mobilier`,
`ignore_terrain_entravant` (même clé que le talent, même lecteur
`MoteurSorts::terrainEntravantIgnore()`), `franchit_fosses_revelees`,
`bonus_deplacement_inconditionnel`, `des_attaque_au_contact`, `appelle_allie`
(`{mercenaire, dormance_quetes}`), `valeur_marchande`, `recupere_sort_ou_competence`, `une_par_quete`.

**`entites[].franchit_mobilier` N'EXISTE PLUS** (retiré le 2026-10-15, sans lecteur ; il était le
jumeau d'`ignore_terrain_entravant`). CE héros traverse les meubles bloquants sans s'y arrêter
(Brassards du Sauvage portés, ou buff de l'Élixir) : décidé par `MoteurSorts::mobilierFranchi()`,
lu par `DeplacementHeros::grille()` et `ResolveurTour`, et la manette reçoit la conséquence dans
`se_deplacer.parametres.destinations`, jamais l'ingrédient. Seuls les MEUBLES sont levés
(`Grille::franchirMobilier()`) : mur de glace, bloc de pierre et terrain bloquant tiennent. Le
déplacement refuse de finir sur un meuble (« On traverse un meuble… », aussi dans
`POST deplacement/apercu` → `atteignable: false`). Un déplacement qui a vraiment franchi du mobilier
ou du terrain gênant par une pièce/un buff porte `payload.franchit: ["mobilier", "terrain gênant"]`.
Fosse révélée ignorée (Élixir) : `pieges_declenches[].type === "piege_ignore"`.

**`entites[].traverse_roche` N'EXISTE PLUS** (publié du 2026-10-09 au 2026-10-15, retiré comme
`franchit_mobilier` & co, sans lecteur). CE héros traverse-t-il la ROCHE ce tour (Traverser la
Pierre, `franchit_mur`) ? Décidé par `MoteurSorts::traverseRoche()`, lu par `DeplacementHeros` ; la
manette reçoit la conséquence — les cases de roche CONNUES à portée figurent dans
`se_deplacer.parametres.destinations` — et le booléen `traverse_roche` de **`POST
deplacement/apercu`** (trajet par trajet, seul `traverse_roche` encore publié) pour prévenir avant
le second tap. Une case non connue (brouillard) reste intouchable : rien ne doit révéler de sol
inconnu.

**Brassard du Garde-Crocs** (« Utiliser un objet », option « Appeler l'allié », créneau d'action,
une fois par quête) : crée un allié *Raptor apprivoisé* (fiche existante) à la case libre la plus
proche, `groupe_mercenaires.recruteur_personnage_id` = le héros, `invoque_par_objet_id` = l'objet ;
payload `{type: usage_objet, allie: {id, nom, x, y}}`. L'allié est joué par son joueur comme tout
allié et **ne survit à aucune quête** (purgé à la victoire comme à l'échec). Raptor vaincu : le coup
fatal porte `objet_dormant: {objet, quetes, personnage}` et `inventaire.quetes_avant_reveil = 2` ;
tant que > 0 l'option disparaît du menu et `/moi` ajoute la ligne « DORMANT : se réveille après N
quête(s) terminée(s) » aux `avantages` de l'exemplaire. Chaque victoire de quête décrémente ; à zéro
le brassard est éveillé. Annonce au hub : `groupe.objets_reveilles` = `{quete_id, objets: [{objet,
personnage}]}` (dernière quête achevée), et `terminerQuete()` renvoie `objets_reveilles`.

**Potion de sagesse ancienne** (`cible: soi`) : rend le premier sort épuisé, à défaut la première
compétence « une fois par quête » dépensée (aucun choix exposé, comme la Potion de rappel) ; une par
héros et par quête (clé `potion:{nom}` du compteur `capacites_utilisees`). `utilisable` (consommables
de `/moi`) et le menu ne l'offrent que s'il y a quelque chose à rendre ; résultat annoncé
(`potion.effets.recupere: {type: sort|competence, nom}`). **Ceinture de Puissance** : `des_attaque` du
menu et de `/moi` incluent déjà le dé quand l'arme n'est pas à distance ; `classe_interdite: magicien`.

## Jungles of Delthrak — la carte (lots B, D, E, 2026-10-09)

Source : livret F9907 p. 4-5, relu à l'image. Tout n'apparaît que sous le thème
`jungles_delthrak` (`terrains.boite`, `mobiliers.boite`, `pieges.boite`) : « le gabarit
dit COMBIEN, le thème dit LESQUELS ». Aucune migration — des lignes de catalogue
(`TerrainSeeder`, `MobilierSeeder`, `PiegeSeeder`), un vocabulaire fermé de mobilier.

**Terrain** (`EtatGroupe.carte.terrain[]`, brouillard inchangé) gagne deux DÉCISIONS
booléennes publiées par le serveur : `entravant` (terrain gênant : sable, toile,
jungle — 2 points de déplacement, `cout_deplacement` vaut déjà 2) et `interdit_arret`
(Mare, Brasier : on les traverse, on n'y finit pas son mouvement). Le client ne les
déduit ni du nom ni du coût (la Rivière gelée coûte 2 sans être « gênante »).
**`carte.terrain[].avantages`** (`string[]`, 2026-10-10) : ce que FAIT la case, en phrases décidées par le
serveur (`MotsClesTerrain::avantages()`, même traducteur que `/guide`) — « coûte 2 points pour y entrer »,
« terrain gênant : coûte plus cher à traverser ». La légende l'affiche telle quelle ; le tableau de textes
local n'est plus qu'un repli. Jamais vide (une case sans effet dit « sans effet à ce jour »).
**`carte.terrain[].pont`** (`bool`, 2026-11-13) : la case est un PONT DE GLACE posé par le parchemin (tuile Glace
magique, `terrains.effet.pont`, `MoteurTerrain::poserPont()`). Le client le dessine comme un pont de glace (teinte et
icône propres) ; il ne le déduit pas du nom. Faux partout ailleurs.

**`entites[].ignore_terrain_entravant` N'EXISTE PLUS** (retiré le 2026-10-15, sans lecteur). CE
héros traverse-t-il le terrain gênant sans payer ? Décidé par `MoteurSorts::terrainEntravantIgnore()`
(talent `ignore_terrain_entravant`, Bracers of the Wild, Spiderstep Elixir), lu par
`DeplacementHeros::grille()` et `ResolveurTour` ; la manette reçoit le RÉSULTAT — le `cout` de chaque
case dans `se_deplacer.parametres.destinations` (1 + 1 + 1 + 1 au lieu de 1 + 2 + 2 + 1 pour un
druide aux Ronces complices), jamais l'ingrédient. Les monstres **Agile** l'ignorent côté moteur
(`Grille::autoriserFranchissement()`).

**PLAQUES DE TERRAIN (2026-10-24, René : « des terrains à plusieurs cases »).** Un BLOC FIXE (Mare et Brasier,
2×2) ou un MOTIF tiré (Jungle, Toile, Sable : une forme de la liste fermée `App\Engine\FormesTerrain`) reste publié
**case par case** dans `carte.terrain[]`, avec deux champs de plus, tous deux décidés par le serveur :
- `groupe_id` (`string|null`) : les cases d'une même plaque partagent le même identifiant (`bloc-N` ou `motif-N`,
  unique dans la carte, sur le patron de `paire_id`). `null` pour une case isolée — et pour toute carte assemblée
  avant ce chantier, qui n'a pas de groupe : elle se lit exactement comme avant.
- `ancre` (`bool`) : **UNE case par groupe** porte `true` — celle du groupe, parmi les cases VISIBLES, la plus proche
  du centre de sa boîte. C'est là que se pose l'icône de REPLI d'une plaque sans pictogramme (`TERRAIN_ICONES`,
  `symboles.js`), et le dessin d'un bloc fixe. Le client ne recalcule ni le groupe, ni l'ancre, ni la forme : il DESSINE ce qu'il reçoit.
- `etendue` (`{x, y, l, h}|null`, 2026-10-24) : sur la case d'ANCRE seulement, le rectangle que couvrent les cases VISIBLES
  du groupe QUAND elles le remplissent entièrement (un bloc 2×2, une bande, deux cases en ligne). Deux usages, décidés ici :
  le **dessin d'un bloc fixe** s'étend sur ce rectangle, et l'**icône de repli** s'y centre. `null` sur un **motif qui porte
  son pictogramme sur chaque case** (chaque case dessine le sien) ; `null` pour une forme qui ne remplit pas son rectangle
  (un L) : l'icône reste sur la case d'ancre. `null` sur toute autre case.
Les trois champs sont publiés pour toute entrée (`null`/`false` hors plaque), sans clé optionnelle.

- **Mare** (*Pool of Water*) : BLOC 2×2 (une plaque, une icône) ; passage sans arrêt ; à la fouille de trésor d'une salle qui en
  contient une, option **`boire_mare`** (`type: boire_mare`, créneau d'action,
  `parametres: {soin, terrain}`), offerte au même endroit et sous les mêmes conditions que
  `fouiller_tresor`, **seulement si le héros a perdu au moins 1 Body**. Elle dépense la fouille
  du héros dans la salle, rend `soin` PV, ne tire aucune carte. Payload
  `{type: "boire_mare", salle, terrain, personnage, soin, pv_body_apres}`.
- **Cheminée** (*Healing Hearth*, First Light p. 7 — « a room containing a fireplace » : la règle
  vise la SALLE) : à la fouille de trésor d'une salle qui contient une `Cheminée`, pour un groupe
  qui joue la boîte `first_light`, option **`soin_cheminee`** (`type: soin_cheminee`, créneau
  d'action, `parametres: {soin: 1}`), offerte au même endroit et sous les mêmes conditions que
  `fouiller_tresor`, **seulement si le héros a perdu au moins 1 Body**. Même geste que la Mare : elle
  dépense la fouille du héros dans la salle, rend 1 PV, ne tire aucune carte. Décidée par
  `MoteurCheminee` (lue par le menu ET le résolveur, jamais recopiée). Payload
  `{type: "soin_cheminee", salle, personnage, soin, pv_body_apres}`, annoncé au journal, sans scène
  de table (comme la Mare).
- **Brasier** (*Bonfire*) : BLOC 2×2 (une plaque) ; passage sans arrêt ; **toute créature** qui le traverse
  lance **1 dé de combat PAR BRASIER traversé pendant un déplacement** (un par `groupe_id`, jamais un par case du
  bloc — « Any creature who moves through the bonfire must roll 1 combat die »), un crâne = −1 Body (nature `feu`).
  Héros : `payload.terrain_jets[]`
  (`{terrain, x, y, face, degats}`, un par jet, dégâts nuls compris) et, s'il y a eu dégât,
  `payload.terrain` (`{nom, chute, fin_tour, degats}`). Monstre : action `terrain_monstre`
  `{monstre, id, degats, jets[], pv_body, vaincu}`. Les alliés mercenaires ne brûlent pas
  (non porté, voir `docs/regles/carte-donjon.md`).
- **Cocon** (*Cocoon*) : mobilier (`carte.mobilier[]`, bloque mouvement ET vue). Option
  **`detruire_par_action_{index}`** (`type: detruire_par_action`, héros au contact, **aucun jet**,
  créneau d'action) ; payload `{type: "detruire_par_action", mobilier, x, y, detruit}`. Détruit,
  il disparaît de `carte.mobilier[]` comme toute pièce détruite.
- **Piège de lianes** (*Grasping Vine Trap*) : piège de sol ordinaire pour la fouille, le saut
  (Body, difficulté 2) et le désamorçage. Marcher dessus : 1 dé de combat. **Bouclier** : payload
  `pieges_esquives[]` (`{type: "piege_esquive", piege, personnage, faces}`), aucun dégât, le héros
  continue, le piège devient `detecte`. **Crâne** : −1 PV, condition `Immobilisé` (déplacement
  interdit), tour clos, état de piège **`retient`** (publié dans `carte.pieges[].etat`, entrée
  durable `retenu: personnage_id`) ; `pieges_declenches[]` porte `retenu`, `retient`,
  `condition_appliquee`. Sortie : l'option existante **`liberer_entraves`** (action du héros tenu
  ou d'un voisin au contact) ; son payload gagne `lianes_detruites[]` et le piège passe à `desarme`.

## The Mage of the Mirror — les sables mouvants (livret F7539 p. 29, 2026-10-15)

Source : quête 8 « The Gathering Storm », note C, relue au livret : « a hero must stand adjacent
to it and try to jump over the quicksand. The hero rolls one combat die… If a black shield is
rolled, the hero successfully lands on the square directly across… Any other result means the
hero lands in the quicksand and starts to sink. To avoid death, tell the hero to immediately
discard any two items (weapons, armor, potions, scrolls, etc.). This ends the hero's turn. On
the hero's next turn, the hero climbs out… onto the square across… » (René, 2026-10-15 : le
héros **choisit** les deux objets — `reference/18` et le plan disaient « au hasard », c'était
faux ; sans deux objets il tombe à 0 PV, à terre, la mort définitive étant refusée.)

**Un TERRAIN du catalogue**, pas une couche : `terrains` « Sables mouvants » (`boite =
mage_du_miroir`, `bloque_mouvement = true`, `bloque_vue = false`), trois clés du vocabulaire
fermé `MotsClesTerrain` — `saut_par_dessus: 2` (profondeur de la bande), `saut_reussi_sur:
bouclier_noir`, `enlise: 2` (objets à abandonner). `carte.terrain[]` le publie comme tout terrain
(brouillard inchangé) avec ses `avantages` en phrases décidées par le serveur ; sa case n'est ni
un passage ni un arrêt (`FabriqueGrille::pour()`, `Grille::arretInterdit()`). **Placement** :
`structure.terrains.sables: {min, max}` (nombre de BANDES, 0..1 aux quatre gabarits) ; le thème dit
si ; une bande de 2 rangées collée à un mur, jamais en salle de départ, jamais devant une
porte/un levier/une épreuve, **sans jamais couper la salle** (contournement d'au moins une case,
plancher de cases libres, une vraie ligne de saut) — la pose est abandonnée plutôt que forcée.
Écart nommé au livret : l'imprimé coupe la salle en deux ; ici le saut est un raccourci risqué.

**Le saut** — option `sauter_sables_{x}_{y}` (`x,y` = première case de sable), `type:
saut_sables`, `creneau: mouvement`, offerte **seulement** depuis une case voisine, avec une
file de sable de la profondeur exacte et une case de réception libre en face, et de quoi payer
les cases traversées (3 points : 2 de sable + la réception, par analogie avec la Fosse).
`parametres: {sable: {x,y}, vers: {x,y}, sens: n|s|e|o, cout: 3, enlise: 2}` — le serveur publie
la DÉCISION, le client ne calcule ni la ligne ni l'arrivée. Résolution : un dé de combat.
Payload `{type: "saut_sables", terrain, terrain_id, sens, depart, en_face, cout, des_lances: 1,
faces: [face], face_requise, succes, franchi, vers, deplacement_restant}` ; sur échec s'y
ajoutent `a_defausser` (0 ou 2), `tombe`, et — si le héros n'a pas deux objets —
`objets_disponibles` et `fin_de_tour: true`. La réponse de `POST /choix` porte `des` (dé
unilatéral, `defensive: "bouclier_noir"`) ; la table reçoit une scène `jet`.

**L'enlisement** — `etat_personnage_quete.enlise` (JSON, **colonne**, jamais le cache) :
`{phase: defausse|sables, a_defausser, sable: {x,y}, vers: {x,y}, terrain}`. Publié par
`entites[].enlise` = `{a_defausser, vers, terrain}` (`null` hors des sables) ; la manette et la
table en tirent un badge. Il survit au round et au snapshot (`Sauvegarde`).

- Phase **`defausse`** — menu FORCÉ, une seule option : `defausser_sables` (`type:
  defausse_sables`, `creneau: interaction`), `parametres: {restantes, objets: [{cle:
  "objet:{id}", inventaire_id, nom, quantite, porte, detail}]}`. `objets` est la **liste
  blanche** : `POST /choix {option_id: "defausser_sables", parametres: {cle}}` abandonne **un
  exemplaire** (une pile compte pour autant d'objets qu'elle en a) et le serveur republie la
  liste, jusqu'à deux. **Un « objet »** = toute unité d'inventaire du héros, **portée ou non** (le
  livret nomme les armes et armures) ; une pièce portée qui part fait recalculer ses dés
  (`Equipement::recalculerCombat()`). Le dernier abandon clôt le tour (`fin_de_tour: true`). Plus
  rien à abandonner : la liste est vide, l'option devient « Sombrer » et le héros tombe (`tombe:
  true`). Payload `{type: "defausse_sables", objet, porte, restantes, a_defausser, tombe,
  fin_de_tour}`.
- Phase **`sables`**, au tour suivant — menu FORCÉ : `sortir_des_sables` (`type: sortie_sables`,
  `creneau: tour`, `parametres: {vers}`) ; si la case d'en face est occupée, seulement
  `attendre` et une `situation` qui le dit (le livret n'en dit rien : il reste enlisé).
  Payload `{type: "sortie_sables", terrain, depart, vers}`. Le tour s'achève.
- Le résolveur refuse tout autre geste à un héros enlisé (422), même forgé.

Les trois types sont dans `JournalCombat::TYPES` (le fil dit le saut, l'abandon, la sortie).

## The Mage of the Mirror — la fosse longue (livret F7539 p. 6, 2026-10-29, lot G)

Source : « Long Pit Trap », relue au livret — le saut par le bout (`at least three squares of movement left`,
un dé de combat, bouclier noir), la chute (2 PV de Body), la sortie « on a subsequent turn… a 5 or 6 on a red die »,
le malus « one less combat die when attacking or defending (but never less than one die) ». Mesure : deux cases.

- **Carte** : `cartes.grille.pieges[]` porte DEUX entrées `{x, y, piege_id, etat, groupe_id}`, liées par
  `groupe_id` (`fosse-longue-1`). Pas de champ publié nouveau : chaque case se publie comme un piège ordinaire
  (`pieges[]`, états `detecte` / `fosse_ouverte`). Une fosse se découvre d'un bloc : une case détectée, c'est
  les deux (`MoteurPieges::changerEtat()`).
- **Option de saut** : `type: "franchissement"`, `parametres: {piege: {x, y}, vers: {x, y}, cout: 3, saut: "long"}`,
  `creneau: mouvement`, id `franchir_long_{x}_{y}` (`x, y` = la case de bout abordée). Le saut court
  (`franchir_…`) n'est jamais offert quand sa réception tomberait dans la même fosse
  (`MoteurFosseLongue::sautCourtAtterritSurLaFosse()`).
- **Résultat** (`franchissement`, `saut: "long"`) : `des_lances: 1`, `faces: [face]`, `face_requise`, `succes`,
  `franchi`, et `vers` (la réception) ou `declenchement` (la chute, un `piege_declenche` avec `dans_la_fosse`).
- **Chute** (`piege_declenche`) : `dans_la_fosse: {malus_des_combat, sortie_sur}` (la décision, lue au catalogue) ou
  `null`. Le fil dit « reste dans la fosse : N dé de combat de moins, et un dé rouge de 5 ou 6 pour se hisser dehors ».
- **État durable** : `etat_personnage_quete.dans_la_fosse` (colonne JSON `{x, y, piege_id}`, jamais en cache). La
  publication l'exprime en décision : `entites[].dans_la_fosse` = `{nom, malus_des_combat, sortie_sur}` ou `null`.
  Un héros n'est « dans la fosse » que si sa position est la case de la colonne (`MoteurFosseLongue::estEnFosse()`).
- **Menu d'un héros dans la fosse** : pas de `se_deplacer`, pas de saut ; une option `sortie_fosse` par case libre qui
  touche sa case (`id` `sortir_fosse_{x}_{y}`, `parametres: {vers: {x, y}, sortie_sur: [5, 6]}`, `creneau: mouvement`).
  Les actions (attaque, sort, objet) restent offertes, avec le malus.
- **Résultat de sortie** (`sortie_fosse`) : `{de, sortie_sur, succes, vers, depart, piege}`. Un dé rouge (d6). La sortie
  prend le déplacement du tour, réussie ou non ; un succès pose le héros sur `vers` et efface la colonne.
- **Malus** : un dé de combat de moins, en ATTAQUE (`ResolveurTour::frapper()`) comme en DÉFENSE
  (`MoteurSorts::desDefenseHerosDetail()`), jamais sous un dé (`MoteurFosseLongue::appliquerMalus()`).

Le type `sortie_fosse` est dans `JournalCombat::TYPES` (le fil dit la sortie, réussie ou non) ; le saut est un
`franchissement`, et sa chute est un `piege_declenche`.

## Garanties

- **Le moteur fait autorité** : `choix` valide l'option contre le dernier menu
  proposé + l'état ; option illégale → 422.
- **Un monstre ne meurt qu'à UN endroit** : `MoteurDegats::infligerAMonstre()`
  (chantier 2026-10-04) décide seul si 0 Body veut dire « vaincu » ou « adopte
  sa phase suivante », quel que soit le chemin de dégâts. Voir §Monstre à
  phases ci-dessus.
- **Cible = active ET révélée** : une attaque comme un sort n'aboutit que sur un
  monstre `actif` **et** `revele` (le menu moteur ne propose d'attaque que sur
  un monstre révélé, et `ResolveurTour` revérifie à la résolution). Un monstre
  dormant (salle non découverte) n'est jamais ciblable, même via un menu périmé.
- **Portes fermées par défaut** : les portes inter-salles sont posées `fermee`
  (close, sans verrou) — infranchissables et opaques. Un héros adjacent l'ouvre
  sans clé (option `ouvrir_porte`, `cause: main`) ; ouvrir est une **interaction
  libre** (ne consomme ni le déplacement ni l'action), donc on s'arrête devant la
  porte, on l'ouvre et on **poursuit** son mouvement s'il reste des points.
- **Déplacement fractionné** : le déplacement du tour se dépense en plusieurs
  fois (`deplacement_restant`) ; l'option « Continuer à se déplacer » porte la
  portée restante. Une **action** jouée APRÈS un déplacement entamé forfait le reliquat
  (`perd_deplacement`, voir §`creneau`) ; avant tout pas, elle ne coûte rien au déplacement.
  Sauter une fosse coûte 2 points et laisse continuer.
- **Sort offensif = ligne de vue** : un sort `degats`/`mental` ne vise qu'une
  cible VISIBLE du lanceur — un mur, une porte fermée **ou une figure interposée**
  (allié comme ennemi) coupe la vue. Le menu ne liste que les cibles en vue et
  `ResolveurTour` revérifie (422 sinon). Un monstre vaincu quitte le plateau
  partagé (`entites`) — plus affiché ni bloquant côté manette/table.
- **La reprise purge les menus en cache** : `POST reprise` oublie les menus
  mémorisés du groupe avant de les régénérer — aucun rejeu d'une option de
  l'état d'avant le TPK (cibles/coordonnées disparues).
- **La reprise restaure les alliés** : les mercenaires recrutés sont sérialisés
  dans le snapshot `debut_quete` et recréés à la reprise (le mercenaire payé
  revient après un TPK, malgré la purge de fin de quête).
- **Héros tombé** : un héros à terre ne bloque ni le passage ni la ligne de vue
  (les figures l'enjambent). Il est **secourable** (option `relever`) seulement
  si un allié est adjacent **et** qu'aucune autre figure n'occupe sa case.
- **Composition des rencontres** : le budget achète « beaucoup de faibles +
  quelques forts » (bas puis haut du tier base), réglable dans `config/jeu.php`
  (`rencontres.forts_par_quete`, `forts_escalade_arc`, `seuil_cout_fort`).
- **PV du boss adaptés au groupe** : les PV Body des **boss/sous-boss** valent
  `pv_catalogue × nb_héros / taille_reference` (référence 4, plancher à 40 %) — un
  boss ne punit plus un petit groupe. Le max est **propre à l'instance**
  (`pv_body_max`, sérialisé au snapshot, +1 élite intégré) ; fuite, régénération et
  jauge affichée l'utilisent. Réglable via `rencontres.boss_pv_adaptatif` /
  `taille_reference`. La piétaille (tier base) garde ses PV catalogue.
- **L'API ne dépend jamais du LLM** : si le job IA échoue (pas de clé, erreur),
  repli (menu générique / narration neutre) — le jeu reste jouable.
- Toute mutation d'état passe par un événement journalisé (`evenements`) puis
  un broadcast `.groupe.etat`.
- **401 en pleine partie** : le client SPA intercepte un `401` (session expirée),
  affiche un bandeau « Se reconnecter » (message français, pas « Unauthenticated »)
  et route vers le login → « Reprendre la partie ». Session LAN longue par défaut
  (`SESSION_LIFETIME=1440`).

## Against the Ogre Horde — les Sorciers du Dread (livret F9528 p. 10-11, 31, 35, 37, 2026-10-16)

Trois sorts de Dread (*Mind Burst* → « Explosion mentale », *Mind Lock* → « Verrou mental », *Dominate* → « Domination ») et trois
Sorciers qui les lancent avec une **réserve de cartes par sort** : Nexrael (tier `base`, 4 cartes de Mind Burst), Xenloth (sous-boss,
5 + 5), Festral (boss, 3 + 3 + 3). Règles en vigueur : `docs/regles/sorts-dread.md` §« Les Sorciers du Dread d'Against the Ogre Horde ».

**Jet en opposition.** Chaque payload d'opposition publie la forme que le fil et la table dessinent déjà (`JetDes.vue`) :
`faces_attaque` (les dés du Sorcier, autant que son Mind), `faces_defense` (ceux du héros), `face_touchante: "crane"`,
`face_defensive`, `touches` (crânes du Sorcier), `boucliers` (boucliers blancs du héros — ou, pour *Mind Burst* qui compare des crânes
BRUTS, les crânes du héros, avec `face_defensive: "crane"`).

Formes de `sort_dread` ajoutées (`resultats[]`, une entrée par victime) :
- *Verrou mental* : `{cible, pv_mind_lanceur, pv_mind_cible, <jet>, cranes_nets, effet_applique, tours_geles?, contresort?}` — `tours_geles` =
  cartes prêtées (un crâne net = un tour, borné par la main du Sorcier). `cranes_nets: 0` → `effet_applique: false`, rien n'est posé.
- *Domination* : `{cible, pv_mind_lanceur, pv_mind_cible, <jet>, cranes_nets, cranes_requis, effet_applique, domine?, fin_domination?,
  actions_domine?: [<action>…], cartes_restantes?}`. Si `domine`, `actions_domine[]` porte, **dans l'ordre**, ce que le MJ a joué avec le héros
  dominé : `domination_deplacement`, puis `domination_attaque` OU `domination_sort`. `JournalCombat::actionsDuTour()` les étale comme des
  actions à part entière — le fil et la table les lisent chacune par son propre arm, avec le héros dominé pour acteur.
- *Explosion mentale* : `{cible, <jet brut>, pv_mind_lanceur_avant, pv_mind_cible_avant, ecart_cranes (signé : > 0 le Sorcier gagne, < 0 c'est
  le héros), pv_mind_apres, degats_mind, mind_absorbe, entre_en_choc, degats_mind_lanceur, pv_mind_lanceur_apres, lanceur_en_choc,
  cartes_restantes}`. Le perdant paie l'écart en Mind — le Sorcier aussi.

Types d'action ajoutés (tous déclarés dans `JournalCombat::TYPES`, une phrase chacun) :
- `{type: "verrou_mental_tour", personnage_id, nom, sort, lanceur: {instance_id, nom}, cartes_avant, cartes_apres, tentative: {des, faces[],
  cranes, seuil, libere}|null, libere, raison: "cartes_rendues"|"cranes"|null}` — le tour d'un héros GELÉ, à l'**ouverture du round**
  (`tour_monstres.actions`) : tour perdu, une carte rendue, puis (s'il en reste) la tentative de libération. `tentative` est `null` quand
  la dernière carte vient d'être rendue (aucun dé pour rien).
- `{type: "verrou_mental_leve", personnage_id, nom, sort, lanceur, raison: "lanceur_vaincu"}` — le Sorcier est tombé : « the effects of that
  spell immediately end ». Publié par le tampon générique (`annonces_automatiques`) du coup qui l'a tué.
- `{type: "domination_deplacement", personnage_id, personnage, de, vers, vers_heros, pieges_declenches[]}`,
  `{type: "domination_attaque", personnage_id, personnage, cible: {personnage_id, nom}, touches, boucliers, degats, pv_body_apres,
  cible_tombee, faces_attaque, faces_defense, face_touchante, face_defensive, portee?: "distance"}`,
  `{type: "domination_sort", personnage_id, personnage, sort, cible, resultat: <payload `sort` du sort lancé>}`.
  **Le héros dominé joue son arme ÉQUIPÉE** (*Against the Ogre Horde* p. 10 : « move, fight, cast spells, and perform any other action »).
  `portee: "distance"` ⇔ il TIRE : arme `portee: distance` non `jetable` (arbalète, arc, fronde), cible en ligne de vue hors contact.
  Il s'arrête sur la première case d'où il voit sa cible et tire sans marcher : `domination_deplacement` n'est alors PAS publié (rien à
  raconter). Déjà au contact de sa cible, il ne marche pas du tout (il frappe de sa case). Sans `portee`, c'est un coup au corps à corps — à MAINS NUES au contact d'une arme qui refuse le contact (`inutilisable_adjacent`,
  prédicat `Objet::interditAuContact()`). Une arme `jetable` n'est JAMAIS lancée par Zargon : il frappe au contact. Un sort, un objet et une
  capacité de classe restent hors du profil (écrit, pas oublié).
- **Le Sorcier qui vient de lancer peut encore marcher, jamais frapper** (*Against the Ogre Horde* p. 10, capacité `mouvement_apres_sort` :
  Nexrael, Xenloth, Festral). Le `sort_dread` du tour est suivi, dans la MÊME action composée (`actions_composites`), d'un
  `deplacement_monstre` ordinaire — `{type, id, monstre, depart, chemin[], vers}`, sans `vol` ni `jambe` — animé comme toute marche de monstre
  (`mouvements`). Il avance vers le héros ou l'allié le plus proche, et n'attaque pas. Aucun déplacement si son sort l'a déjà déplacé (*Fuite*),
  s'il vole déjà (`vol_draconique`), s'il est enchaîné ou immobile.

**Plusieurs rounds dans une même réponse.** Quand un gel de *Mind Lock* prend leur tour à tous les héros debout à l'ouverture du round, plus
personne ne peut déclencher la phase suivante : le moteur la rejoue d'elle-même (`tour_monstres.actions` porte alors les actions de plusieurs
rounds, dans l'ordre) jusqu'à ce qu'un héros retrouve la main — au plus la réserve du Sorcier (borne : 8 rounds).

**Fiche du héros.** La condition `Verrou mental` (`entites[].conditions[]`) publie `effet_source` : « Gelé pour N tours encore (il tient N
cartes de Verrou mental) : … » — décidé par `VerrouMental::texte()`, jamais re-déduit par le client. La condition n'a aucun compteur
(`duree: 0`) ; ce que le gel COMPTE vit dans `etat_personnage_quete.verrou_mental` `{lanceur_id, sort, cartes}` (migration
`2026_10_16_100000_verrou_mental_sur_etat_personnage_quete`), porté par le snapshot (`Sauvegarde`).

**État de choc d'un MONSTRE.** `instances_monstres.pv_mind` à 0 sur une fiche qui a du Mind : 1 dé d'attaque et 2 de défense au plus
(`InstanceMonstre::estEnChoc()`, dérivé de la jauge). Pas de nouveau champ publié.

**Réserve de cartes et garde personnelle.** `monstres.capacites.reserve_cartes` (`{sort: nombre}`) est armée à chaque placement dans
`instances_monstres.habillage.dread_etat.cartes` ; `capacites.garde_personnelle` (`{monstre, attaque, defense}`, Festral) pose
`habillage.dread_etat.garde_personnelle` sur les figures de ce nom partageant la salle du chef. Aucun des deux n'est publié tel quel.

## The Mage of the Mirror — la malédiction du loup-garou (livret F7539 p. 10-11, 2026-10-16)

Le sort de Dread *Werewolf's Curse* (« Malédiction du loup-garou ») est porté. Règles en vigueur : `docs/regles/sorts-dread.md` §« La malédiction du loup-garou ».

**Le sort.** `sort_dread` dont `resultats[]` porte, en plus des clés de contrôle, `de_malediction` (le d6 brut du lancer) : `6` → `effet_applique: false`, rien n'est posé ; tout autre résultat → `effet_applique: true` et la condition `Malédiction du loup-garou` est posée sur la cible. La résistance est `un_de_rouge_six` (`MotsClesSortDread::RESISTANCE_UN_DE_ROUGE_SIX`).

**Les deux états (conditions du catalogue, `GET /api/moi`, fiche `entites[].conditions[]`).** Aucun nouveau champ publié : chacune porte sa description, que la fiche affiche.
- `Malédiction du loup-garou` — DURABLE, `duree: 0`, effet `malediction_loup`. Elle ne tombe qu'à un remède : la **Potion d'aconit** (objet nouveau, `retire_condition`) ou la **Potion de restauration supérieure** (clause ajoutée). Elle survit à la fin de quête (source `sort_dread:`, non purgée par `reinitialiserQuete()`).
- `Forme de loup` — `duree: 0`, effet `forme_loup`, `inattaquable`, `action_interdite`. Posée au jet de transformation, retirée à la **fin de la phase des monstres** (le tour de Zargon). Un héros sous cette forme ne reçoit ni potion ni échange (`MenuMoteur` n'en propose pas, `MoteurPotions::boire()` et `SeanceEchange::resoudre()` le refusent).

**Types d'action** (tous déclarés dans `JournalCombat::TYPES`, une phrase et une scène chacun) :
- `{type: "malediction_jet", personnage_id, nom, faces: [d6, d6], total, transforme}` — le jet de DEUX dés rouges, à l'**ouverture du round** (`tour_monstres.actions` ou `captifs_repris`), pour chaque héros maudit, transformé ou non. `transforme: true` (total ≥ 10) : la forme est posée et le tour du héros est perdu (aucun menu).
- `{type: "loup_deplacement", personnage_id, personnage, de: {x, y}, vers: {x, y}, vers_heros: string|null, pieges_declenches: []}` — le pas du loup pendant la phase des monstres, **avant** les créatures de Zargon. Vitesse : celle du Loup géant (9). Aucun piège.
- `{type: "loup_attaque", personnage_id, personnage, cible: {personnage_id, nom}, touches, boucliers, degats, pv_body_apres, cible_tombee, faces_attaque, faces_defense, face_touchante, face_defensive}` — la morsure : 6 dés d'attaque (ceux du Loup géant), défense du héros mordu, source `attaque_monstre`. Une scène d'attaque (`genre: attaque`).
- `{type: "loup_reprend_forme", personnage_id, nom}` — fin de la phase des monstres : la forme se retire, le héros revient sous le contrôle de son joueur.

**Le tour du loup** est joué par la couture `HerosJoueParLeMj` avec le profil `ControleMj::loupGarou()` (interne : non publié).

**Round sans héros jouable.** Un groupe dont tous les héros sont sous forme de loup à l'ouverture du round ne reste pas figé : la phase des monstres se rejoue d'elle-même, comme pour un gel de *Mind Lock* (borne : 8 rounds). Un donjon vidé attend aussi le retour de forme avant de se clore.

**Ce que la règle ne dit pas, et que nous tranchons** (écrit, pas deviné) : la figurine du loup est inerte pendant le tour des héros (ni attaquable, ni agissante) ; les PV sont ceux du héros, sans changement à la transformation ni au retour ; les biens restent au héros, inutilisables sous forme de loup ; la morsure d'un *loup-garou* (monstre errant de la quête 7) n'est pas portée — aucun loup-garou n'est au bestiaire.

## Dangers mobiles autonomes — le rocher roulant et la brume de la mort (2026-10-23)

Décision de René (2026-10-15, Q3/Q6 de *Kellar's Keep* et de *Witch Lord*) : **une seule mécanique** « danger mobile
autonome », deux catalogues (`dangers`, `DangerSeeder`) — rocher roulant (*Kellar's Keep* q. 3, F4543 p. 12-13) et
brume de la mort (*Return of the Witch Lord* q. 3, F4193 p. 13). État durable : `cartes.grille['dangers']`. Règles :
`docs/regles/carte-donjon.md` § « Dangers mobiles autonomes ».

### Publication — `EtatGroupe.carte.dangers[]`

- Forme : `[{nom, x, y, etat}]`, `etat` ∈ `roule` (rocher en mouvement), `actif` (brume), `bloc` (rocher arrêté : passage
  bloqué, dessiné en bloc plein).
- Filtrée par le brouillard (une case non connue n'est pas publiée). **Jamais publié** : le rocher en attente (`attente`,
  il tombera au passage de sa case déclencheur) et la brume détruite (`detruit`).
- Le serveur publie la décision : ni trajectoire ni destruction ne sont recalculées côté client.

### Frapper une brume — option `frapper_danger_{index}`

- `type: 'frapper_danger'`, `parametres: {danger: index, nom}` ; offerte dans le menu d'un héros au **contact orthogonal**
  d'une brume `actif` (`MenuMoteur`, `MoteurDanger::brumesAuContact()`). Icône manette : `swords` (`ActionTab.vue`).
- `POST /choix` `{option_id: "frapper_danger_{index}"}` : le résolveur revérifie l'index (`entreeBrume()`, 422 si périmé)
  et le contact (422 hors de portée). Une **Lame des Esprits** en main détruit la brume ; une autre arme ne lui fait rien
  (`danger_sans_effet`). Le coup coûte l'action du héros.

### Tempête contre une brume — `lancer_sort` avec `cible_type: 'danger'`

- Les brumes actives rejoignent la liste `cibles[]` **du seul sort qui les détruit** (la Tempête, `cible: monstre` au
  catalogue) : `{type: 'danger', id, nom}`. `id` est **à partir de 1** (`index + 1`), comme toute cible — la validation de
  `parametres.cible_id` exige `min:1`. La ligne de vue s'applique comme aux monstres.
- `POST /choix` `{option_id: "lancer_sort", parametres: {cle: "sort:{id}", cible_id, cible_type: "danger"}}`.
  `cible_type` accepte désormais `monstre | heros | danger` (`ChoixController`).
- La Tempête n'a **aucun autre effet** sur la brume (ni tour sauté, ni jet de Mind) : elle la détruit.

### Journal — types `danger_*` (`JournalCombat::TYPES`, déclarés et rendus)

| `type` | Payload | Quand |
|---|---|---|
| `danger_chute` | `{danger, x, y, heros}` | le dernier héros debout a franchi la case déclencheur du rocher |
| `danger_roule` | `{danger, distance, x, y, bloc, touches: [{heros, degats, faces}]}` | tour du MJ : le rocher roule de la somme de deux dés rouges ; `bloc` s'il s'écrase au mur ; `faces` = les dés de combat (sans défense) |
| `danger_avance` | `{danger, x, y, pas, touches: [{heros, degats, faces: []}]}` | tour du MJ : la brume glisse ; `faces` vide (coup sec, 1 PV par héros traversé) |
| `danger_detruit` | `{danger, par, heros, x, y}` | Lame des Esprits au contact, ou Tempête |
| `danger_sans_effet` | `{danger, heros, arme, x, y}` | frappe au contact sans arme qualifiée |

Les mouvements (`danger_roule`, `danger_avance`) sont journalisés par le moteur au tour du MJ, en tête de
`ResolveurTour::phaseMonstres()` — et, quand le donjon est NETTOYÉ (plus aucun monstre actif, `phaseMonstres()` sautée),
dans la branche de `ouvrirNouveauTour()` : la quête continue, Zargon joue encore.

### Clé de réponse — `tour_dangers`

- Présente seulement dans la branche « donjon nettoyé » (où `tour_monstres` n'existe pas) : la liste des payloads
  `danger_*` joués ce tour. Dans les autres cas les mouvements passent par `tour_monstres` (la phase des monstres).

## Magrian (Rise of the Dread Moon) et le Deflect de Gruzbella — réactions nouvelles (chantier EXT-MAGRIAN, 2026-10-23)

**Contrat ajouté avant le payload**, comme la règle l'exige. Toutes ces réactions sont à usage unique, sans action,
pour la rencontre (`capacites_reactives_utilisees`, colonne du snapshot) ; le vocabulaire est fermé
(`MotsClesReactionMj::CAPACITES`, testé dans les deux sens).

- **`reactions_mj[]`** (*Le MJ réagit au sort d'un héros*) — nouvelle `mecanique` **`"consomme_magie"`** (*Consume Magic*),
  `issue: "annule"` : le sort est annulé (`sort_annule: true`, sans effet) et le porteur regagne des PV de Body.
  Champ ajouté : **`soin`** (entier) = PV de Body réellement regagnés, plafonnés au maximum de la figure (`0` si elle y
  est déjà). Politique : la capacité ne vise que le sort qui prend le camp du MJ (un sort sans cible monstre n'est pas
  une réaction), quel que soit le monstre visé ; elle n'exige ni vue, ni éveil.

- **`reaction_monstre`** (valeur d'une action qui blesse une figure, et entrée de journal `type: "reaction_monstre"`) —
  deux valeurs nouvelles :
  - **`"redirige_attaque"`** (*Deflect* de Gruzbella) : l'action est une `attaque` de HÉROS dont la **cible est un HÉROS** :
    `cible: {personnage_id, nom}`, `personnage` (l'attaquant), `touches`, `boucliers`, `degats`, `pv_body_apres` (du héros
    frappé), `cible_tombee`, et **`detournee_de: {instance_id, nom}`** (la figure qui a détourné le coup). Le héros frappé
    répond avec SA défense (`HerosJoueParLeMj::frapperUnHeros()`, la même frappe que la Domination).
  - **`"reflexion"`** (*Reflection* de Magrian) : le coup qui l'aurait achevée retombe sur un héros en vue. L'action
    d'attaque porte `degats: 0` et `pv_body_apres` de la figure **inchangé**. L'entrée de journal `reaction_monstre`
    (`mecanique: "reflexion"`) porte **`cible: {personnage_id, nom}`** : c'est elle qui nomme le héros touché, et les
    dégâts qu'il subit sont ceux du coup, sans jet de défense.

- **Événements `reaction_monstre` de début de tour** :
  - **`mecanique: "terreur"`** (*Terror*) — posée au début du tour du PREMIER héros (ordre de la liste des états) qui a
    une figure en vue capable de Terror, `cible: {personnage_id, nom}`. Pour CE tour seulement, la figure est
    intouchable par les sorts et les coups de ce héros : le menu ne propose pas la cible (`ciblesPourArme`,
    `ciblesBalayees`, `genererBrut`, liste des sorts), et le résolveur refuse (`frapper()`, rayon, zone). Levée à la fin
    de SON tour (« Terminer le tour ») : un événement `condition_terminee` (`condition: "terrorisé…"`,
    `pourquoi: "la durée est écoulée"`) l'annonce. Un filet au début du tour du MJ lève toute Terreur restante.
    État durable : `habillage.conditions.terrorise` (libellé `terrorisé (intouchable pour le héros dont c'est le tour)`)
    et `habillage.terreur_de` (identifiant du héros désigné).
  - **`mecanique: "realite_decalee"`** (*Shift Reality*) — au début du tour du MJ, avant les créatures : `sort` = le nom
    du sort de Dread lancé (le premier de son répertoire encore disponible, dans l'ordre du répertoire). Le sort qui suit
    est un `sort_dread` ordinaire, qui paie son budget (sauf « à volonté »). Sans sort utilisable, rien n'est dépensé.

- **`attaque`** — champ **`detournee_de`** `{instance_id, nom}` uniquement sur une frappe détournée (voir
  `redirige_attaque` ci-dessus). Le fil de combat le lit via la phrase de `reaction_monstre`.

Rendu : **sans nouveau code front** — les phrases sont dans `JournalCombat` (`reaction_monstre`, `reactions_mj`),
`LignesEffetsAutomatiques` (entrées de journal), `SceneDeTable` (défense réactive) ; le compendium
(`resources/js/compendium.js`) porte les libellés des cinq clés.
## Kellar's Keep & Spirit Queen — salle dangereuse, portes à condition, métamorphe (2026-10-23, chantier EXT-RESTES)

Source : livret F4543 (Kellar's Keep, q. 4 note D p. 15 ; q. 6 note A p. 19 ; q. 9 notes A et D p. 25) et livret G0053 (Spirit
Queen's Torment, q. 13 note A p. 31). Règles en vigueur : `docs/regles/carte-donjon.md`, `docs/regles/combat-et-tour.md`,
`docs/regles/bestiaire-et-rencontres.md`.

### Menu — `POST /choix`

- **Désamorcer une fournaise** : une option `type: "desamorcage"` (la MÊME que le piège), avec
  `parametres: {mobilier: {x, y}}` au lieu de `parametres.piege`. `jet: {attribut: "body", difficulte}` n'est publié que pour
  un héros qui lance un jet de Body ; un Nain ou un Explorateur (« sans outils ») reçoit le libellé « 1 dé de combat (seul le
  bouclier noir rate) » sans `jet`. Présente si le héros peut désamorcer (`MoteurPieges::peutDesamorcer()`) et est au contact
  orthogonal du meuble ; le résolveur revalide la même question sur l'état vivant. **Jamais** pour la forge des nains.
- **Forcer une porte à condition** : `type: "forcer_porte_condition"`, `id: "forcer_porte_condition_{x}_{y}_{cote}"`,
  `parametres: {porte: {x, y, cote}}`. Le libellé porte le seuil chiffré (« 2 dés rouges, total inférieur à ton Corps de départ
  (8) »). Interaction libre : ouvrir ne ferme pas le tour, un jet raté le ferme. Icône manette : `lock_open`.

### Résultat d'action

- `desamorcage_mobilier` : `{type, option_id, libelle, mobilier: {nom, x, y}, succes, desarme, methode: "trousse"|"sans_outils",
  …détail du jet}`. Journalisé `jet`. Un échec ne frappe pas et ne ferme pas le tour.
- `forcer_porte_condition` : `{type, option_id, libelle, porte: {x, y, cote}, verrou, attribut: "corps"|"esprit",
  comparaison: "strict"|"inclusif", valeur, faces: [d6…], total, reussi}`. `faces` a UN élément pour le Nain devant la porte de
  l'Est, DEUX sinon. `reussi: true` révèle la salle derrière la porte.

### Annonces — `annonces_automatiques` (tampon générique, `TamponAnnonces::annoncer()`)

| `type` | Payload | Quand |
|---|---|---|
| `salle_dangereuse` | `{moment: "fin_deplacement"\|"fin_tour", mobilier: {nom, x, y}, personnage: {id, nom}, faces, touches, degats, pv_body_apres, tombe}` | un héros finit son déplacement (forge) ou son tour (fournaise) DANS la salle : un dé de combat, un crâne = 1 PV. Une salle = un dé, quel que soit le nombre de meubles. Annoncé même sans crâne. |
| `metamorphe_tirage` | `{monstre, carte, tire, definitif}` | à chaque mort du métamorphe : la carte tirée ; `definitif: true` quand elle égale la carte qui vient de tomber (mort pour de bon) |

`JournalCombat::TYPES` déclare `salle_dangereuse`, `desamorcage_mobilier`, `forcer_porte_condition`, `metamorphe_tirage` ; le test
`AnnoncesEffetsAutomatiquesTest` les confronte aux sources dans les deux sens. La table ne rend pas de scène pour ces types : le
fil les dit, comme pour le coup de corne (`coups_de_corne`).

### Carte — `EtatGroupe.carte.portes[].verrou`

- Nouvelle valeur : `"condition"` (porte à condition, Kellar's Keep). Son état reste `fermee` : c'est un jet, pas une clé. La
  manette affiche le libellé de l'option, jamais le type du verrou seul (`ApercuSalle` le traduit en « jet à réussir »).
- Une porte à condition ne se pose que sur une arête de BOUCLE, au plus une par carte (`AssembleurCarte::marquerPortesDeCondition()`).

### Meubles — `mobiliers.effet.salle_dangereuse` (vocabulaire `MotsClesMobilier`)

`{moment: "fin_deplacement"|"fin_tour", exempte: "nain"|null, desamorcable: bool}`. Une cellule active (posée, non détruite,
non désarmée) ; l'état `desarme: true` est écrit dans `cartes.grille.mobilier[i]` (durable, jamais en cache).

### Fiche — `monstres.capacites.metamorphe`

`{forme_de_depart: "Abomination", paquet: ["Gobelin", "Squelette", "Orque", "Zombie", "Momie", "Guerrier du Chaos", "Gargouille",
"Abomination"]}` : le paquet déclaré (les huit cartes 2021 de la boîte de base, ordre déclaré). La forme courante reste dans
`instances_monstres.monstre_id`, l'origine dans `origine_monstre` (sans migration). Un changement de forme se dit par
`changement_phase` comme toute forme, sans `synchro` : les sorts actifs ne cessent pas.

## Spirit Queen's Torment — les terrains des tours (lot H des restes, livret G0053 p. 13-15, 2026-10-29)

Quatre terrains, tous `boite = spirit_queen` (posés seulement sous ce thème, jamais dans la salle de départ). Trois se posent sur
une SALLE ENTIÈRE (`terrains.pose = "salle"`), le vent sur chaque couloir (`pose = "couloirs"`). Aucun ne bloque ni la marche ni la
vue : le plancher de jouabilité et la connectivité n'en sont pas touchés. Les illustrations ne sont pas générées ici.

### Carte — `EtatGroupe.carte.terrain[]` (inchangé en forme)

Les quatre tuiles sortent dans la liste existante, `nom` et `avantages` lus du catalogue. Une salle entière est une PLAQUE (`groupe_id`
`salle-N`, `ancre` sur une case) : une icône de repli (`TERRAIN_ICONES`). Un couloir est une case ISOLÉE, sans groupe : la teinte seule.

| Tuile | Teinte (`TERRAIN_TEINTES`) | Icône de plaque | Pose | Coût |
|---|---|---|---|---|
| Courant contraire | `courant` (rayure horizontale) | `waves` | salle | 2 (monstres : 1) |
| Sol meuble | `meuble` (mouchetis brun) | `landslide` | salle | 1 |
| Courant porteur | `porteur` (pointillé) | `surfing` | salle | 1 (+2 cases à la première entrée) |
| Vent de couloir | `vent` (chevrons) | — | couloirs | 1 |

### Déplacement — `se_deplacer` et `apercu` (inchangés en forme, valeurs nouvelles)

- `se_deplacer.parametres.destinations[].cout` : les points DÉPENSÉS (un courant porteur ne réduit jamais le coût ; il ajoute au
  budget). Une destination peut être atteignable grâce au courant : elle figure dans la liste, rien d'autre ne change côté manette.
- **Aperçu** (`POST …/apercu`, `ResolveurTour::apercuDeplacement()`) : deux champs ajoutés. `bonus_courant` (int, les points gagnés par
  le trajet sur un courant porteur, pris une fois) et `enlise_sol` (bool, CE pas enlise le héros sur le sol meuble). `restant_apres`
  tient compte du gain : `max(0, restant + bonus_courant − cout)`. `atteignable` est faux si le héros est enlisé et que son dé est impair.
- **Dé impair sur le sol meuble** : `se_deplacer` n'est pas offert (`destinations` vide) à un héros enlisé dont le dé est impair ; à
  un héros NON enlisé, la salle ne se traverse pas — la première case de sol meuble est la dernière case atteignable de la direction.

### Héros — `entites[]` (carte de l'état de groupe)

- `enlise_sol` (bool) : le héros est enlisé dans le sol meuble. Durable (`etat_personnage_quete.enlise_sol`, migration
  `2026_10_29_150000`). Il ne sort qu'à un dé de déplacement PAIR (il marche alors de base + d6). Badge `enlise_sol` dans `game.js`.

### Choix — `pousser_vent` (menu forcé)

Après un bouclier (blanc ou noir) à la fin d'un mouvement sur un couloir venté, le menu ne propose QUE les directions décidées au
dé, une option par direction :

```
{ "id": "pousser_vent_e", "libelle": "Se laisser porter vers l'est (2 cases)", "type": "pousser_vent", "creneau": "interaction",
  "parametres": { "direction": "e", "cases": 2, "directions": ["e", "o"] } }
```

- Directions : `e`, `o`, `s`, `n` (ordre fixe E, O, S, N). `parametres.directions` est la liste BLANCHE décidée au dé ; le résolveur la
  revalide contre `etat.vent_choix` ET contre la géométrie du moment (`MoteurVents::directions()`) : une figure entrée sur la
  trajectoire entre-temps annule la direction (422).
- `POST …/choix` : `{option_id: "pousser_vent_e", parametres: {direction: "e"}}`. `direction` est déclaré dans la whitelist du
  contrôleur (`parametres.direction`, `in: e, o, s, n`) : sans cette déclaration, il est retiré avant le résolveur.
- État durable : `etat_personnage_quete.vent_choix` (json `{x, y, cases, directions}`, migration `2026_10_29_160000`), porté par le
  snapshot (`Sauvegarde`, `??` pour les anciens).

### Déplacement — `payload.vent` (le dé de combat à la fin du mouvement)

`payload.vent` = `{face: "bouclier" | "crane", etat: "choix" | "zargon" | "sans_effet", cases, directions?, direction?, depart?, vers, pieges, degats, terrain_jets}`.
`etat: "zargon"` : la poussée a eu lieu, `payload.vers` est alors la case d'arrivée réelle. `etat: "choix"` : un choix est ouvert.

### Annonces — `JournalCombat::TYPES`

| `type` | Payload | Quand |
|---|---|---|
| `pousser_vent` | `{direction, cases, depart, vers, terrain_jets, pieges_declenches, degats}` | le choix du héros, résolu (`kind: jet`) |

Les autres annonces passent par le type `deplacement` existant : `enlisement_sol` (`{etat: "enlise"|"degage", terrain, degats}`),
`bonus_courant` (entier : « profite du courant porteur : +N cases »), `vent` (ci-dessus).

### Compatibilité

- Migrations additives : `terrains.pose` (`2026_10_29_140000`), `etat_personnage_quete.enlise_sol` (`2026_10_29_150000`),
  `etat_personnage_quete.vent_choix` (`2026_10_29_160000`). Trois tuiles et deux gabarits de clés sont posés par `TerrainSeeder` et
  `GabaritQueteSeeder` (`updateOrCreate` : aucune ligne existante n'est réécrite).
- Gabarits : `structure.terrains` gagne `courants`, `sol_meuble`, `courants_porteurs`, `vents` (`min`/`max` 0..1 aux quatre gabarits).

## Mage of the Mirror — grille de fer et clé de laiton (2026-10-29, lot F du plan restes)

Source : livret F7539 (*The Mage of the Mirror*) — p. 4 (« Portcullises x4 » : « Heroes and monsters cannot see through a
portcullis until it is opened »), p. 6 (« Brass Key » : « used to open a portcullis in several quests »), quête 7 notes C-D (la
clé dans le râtelier d'armes de la salle C, la grille en salle D), quête 10 note G (« a hero must roll less than their Body Points
on two red dice to force the portcullis open. Each hero may try once per turn »). Décisions : `docs/plan-restes-extensions-2026-10-29.md`,
lot F, F1 (la force vaut pour toute grille) et F2 (la clé quitte le sac en fin de quête). Règles en vigueur :
`docs/regles/carte-donjon.md` (« LA GRILLE DE FER »), `docs/regles/exploration-et-fouille.md`.

### Menu — `POST /choix`

- **Forcer la grille** : `type: "forcer_grille"`, `id: "forcer_grille_{x}_{y}_{cote}"`, `parametres: {porte: {x, y, cote}}`. Une
  option PAR grille fermée adjacente (case d'embrasure à distance 1) ; jamais après son ouverture. Le libellé porte le seuil chiffré
  (« Forcer la grille de fer — 2 dés rouges, total inférieur à ton Corps de départ (8) »). Interaction libre ; un jet raté ferme le
  tour (« their turn ends », décision du plan restes : la quête 10 dit seulement « once per turn »). Icône manette : `fence`.
- **Ouvrir la grille avec la clé** : l'option `ouvrir_porte_{x}_{y}_{cote}` existante, libellée « Ouvrir la grille de fer (clé) ».
  Offerte seulement si le héros porte la « Clé de laiton » (`MoteurPortes::possedeCle()`, le lecteur de la porte à clé). Ni jet ni tour
  fermé. La clé reste au sac jusqu'à la fin de la quête (F2).

### Résultat d'action

- `forcer_grille` : même forme que `forcer_porte_condition` — `{type: "forcer_grille", option_id, libelle, porte: {x, y, cote},
  verrou: "grille de fer", attribut: "corps", comparaison: "strict", valeur, faces: [d6, d6], total, reussi}`. `valeur` est le Corps
  de DÉPART (`pv_body_max`, comme la porte à condition de Kellar's Keep, F4543 p. 19 : « their starting number of Body Points »).
  `reussi: true` ouvre la grille et révèle la salle derrière (cause journalisée `force_grille`).
- `ouvrir_porte` : `cause: "cle"`, inchangé.

### Fouille — le râtelier qui porte la clé

- `fouille_mobilier` : la PREMIÈRE fouille du râtelier (aucun héros ne l'a encore fouillé) donne sa table ordinaire ET la clé :
  `cle_de_laiton: {objet: {id, nom, …}, …rangement}`, à côté du butin de la table (`objet`). Les fouilles suivantes ne la donnent
  plus. Le fil dit « X trouve aussi une Clé de laiton ». La clé est hors marché, de rareté `unique` : aucune table de butin ne la tire.

### Carte — `EtatGroupe.carte.portes[]`

- Nouvelle valeur : `verrou: "grille"` (état `fermee` : elle bloque le passage ET la vue, comme toute porte non ouverte).
  Publiée SOUS LE BROUILLARD comme toute porte : `EtatGroupe::portes()` ne la publie que si l'une de ses deux cases est connue.
- `symbole_url` : `/images/livrets/portes/verrou-grille.webp` tant que la grille est fermée — la herse du livret (F7539 PDF 3, à côté
  de « Portcullises x4 », extraite par l'orchestrateur le 2026-10-29). Ouverte, c'est un passage ouvert ordinaire. Sans fichier, `null`
  et l'icône `fence` reste le repli.
- Une grille ne se pose que sur une arête de BOUCLE, au plus une par carte, sous le thème `mage_du_miroir` seul
  (`AssembleurCarte::marquerPortesDeGrille()`). La salle du râtelier qui porte la clé est atteignable sans franchir la grille ni
  aucun autre verrou (`AssembleurCarte::salleDeLaCle()`).

### Annonces

- `JournalCombat::TYPES` déclare `forcer_grille` : la même phrase que `forcer_porte_condition` (le verrou, le total, la condition,
  l'échec qui achève le tour). `porte_ouverte` reste écrit seul, comme toute ouverture (l'action la dit déjà).

### Fin de quête — la clé quitte le sac

- À `terminerQuete()` (victoire et vote de sortie, ses deux chemins) et à `echouerQuete()` : les lignes d'inventaire dont l'objet
  porte l'effet `objet_de_quete` (`MotsClesEquipement::OBJET_DE_QUETE`) sont retirées, pour chaque héros du groupe
  (`Equipement::purgerObjetsDeQuete()`). Aucun champ publié : l'inventaire se relit après la fin de quête.

## Constructeur de campagnes (lot K1, 2026-11-13, `docs/plan-mode-classique.md` §3, §8, §8 bis)

Le **socle serveur** du constructeur : le format d'une campagne construite, sa validation, son stockage et son
import/export. Le producteur de carte est le lot K2, les notes « quand → alors » le lot K3. Le serveur MCP (§8 bis)
appelle les **mêmes services**. **L'écran** (lots B1/B2, 2026-11-16) est la page publique `/constructeur` : il ne valide
rien lui-même — chaque modification part à `POST /validation` (débouncée) et les refus affichés sont ceux du serveur.

⚠ **Le document est lu dans le CORPS BRUT de la requête** (`ConstructeurController::document()`), jamais par
`$request->json()` : le middleware `ConvertEmptyStringsToNull` y change tout texte vide en `null`, et un texte
d'ouverture vide — permis — était refusé (trouvé en éprouvant l'écran, 2026-11-16).

Routes **PUBLIQUES**, comme `/api/parametres` (jeu en LAN) : aucune autorisation, aucune session de groupe. Rien de ce
groupe de routes ne touche une partie en cours.

| Méthode | Route | Corps | Réponse |
|---|---|---|---|
| GET | /api/constructeur/catalogues | — | **Catalogues** (voir plus bas) : slugs posables par couche, classes, vocabulaires fermés. 200. |
| GET | /api/constructeur/campagnes | — | `{campagnes: [Résumé…]}` (voir plus bas). 200. |
| GET | /api/constructeur/campagnes/{slug} | — | Le **document** de la campagne, tel que PUT l'accepte. 200, ou 404 si le slug est inconnu. |
| PUT | /api/constructeur/campagnes/{slug} | le **document** (voir plus bas) | Crée ou remplace la campagne de ce slug. 200 `{campagne: Résumé}`. **422** `{message, refus: [Refus…]}` si le document est invalide, **ou si son `slug` ne vaut pas celui de l'URL** (code `slug_non_concordant`). Rien n'est enregistré en cas de refus. |
| POST | /api/constructeur/validation | le **document** | 200 `{refus: [Refus…]}` — **valide sans rien enregistrer**. Liste vide = valide. |
| GET | /api/constructeur/campagnes/{slug}/export | — | Le fichier `.json` : le document **plus** `empreinte` (clé de premier niveau, voir plus bas). Entête `Content-Disposition: attachment`. 200, ou 404. |

Pas de route de **suppression** ni de **route HTTP d'import** dans ce lot : l'import est le service
`CampagnesConstruites::importer()` (le MCP et les tests l'appellent) ; l'écran d'import viendra avec B2.

### Le document (format 1)

Le document EST l'objet `campagne` : **pas de clé englobante**. Toute clé absente de la liste ci-dessous est refusée
(`cle_inconnue`, en la nommant). Une clé du format est **obligatoire** ; une clé marquée *nullable* accepte aussi `null`.

```
campagne {
  format: 1,                       // entier ; seule la valeur 1 existe (sinon format_inconnu)
  slug: "…",                       // [a-z0-9-]+, 100 caractères au plus ; identifie la campagne (unique)
  titre: "…",                      // texte non vide, 200 caractères au plus
  auteur: "…" | null,              // nullable, 200 caractères au plus
  mention: "…" | null,             // crédit / copyright, texte libre — nullable, 500 caractères au plus
  prerequis_heros: ["…"],          // slugs de classes_heros (nom de la classe) ; liste, peut être vide
  plateau: {
    largeur: n, hauteur: n,        // entiers ≥ 1
    salles: [{ id, x, y, l, h, parties? }]   // rectangles ; id = [A-Za-z0-9_-]+, unique ; x, y ≥ 0 ; l, h ≥ 1
  },                               // tout le reste du plateau est COULOIR
  quetes: [ quete… ]               // dans l'ordre de jeu ; peut être vide (brouillon)
}
quete {
  slug: "…",                       // [a-z0-9-]+, 100 caractères au plus ; unique entre les quêtes de la campagne
  titre: "…",                      // texte non vide, 200 caractères au plus
  ouverture: "…",                  // texte lu à la table (peut être vide)
  monstre_errant: "…" | {slug, nombre?, …profil} | null,   // slug (catalogue `monstres`), ou plusieurs figures à profil (lot E1)
  salles_ouvertes: [id…],          // ids de salles du plateau ; les autres salles sont FERMÉES (pleines)
  portes:   [{ x, y, cote: n|e|s|o, type: normale|secrete, verrou? }],   // verrou : lot K5a, voir « Portes verrouillées »
  blocs:    [{ x, y }],            // cases de COULOIR condamnées
  mobilier: [{ slug, x, y, rotation: 0|90|180|270 }],
  monstres: [{ slug, x, y }],
  pieges:   [{ slug, x, y, introuvable?, indesarmable? }],   // drapeaux : lot K5d, voir « Pièges de quête »
  terrain:  [{ slug, x, y }],
  depart:   { x, y },
  recompense: { or: entier ≥ 0, partage: groupe|par_heros } | null   // nullable
}
```

- **`parties`** (facultative, René 2026-11-19 : « respecte le plan du board ») : les rectangles DE PLUS d'une salle qui
  n'est pas un rectangle — le plateau officiel en a une, en L au sud-est (x 17-20 sur y 10-12, plus x 18-20 sur y 13 :
  `{id: "se-1", x: 17, y: 10, l: 4, h: 3, parties: [{x: 18, y: 13, l: 3, h: 1}]}`). Chaque partie `{x, y, l, h}` est
  dans le plateau, ne chevauche ni sa salle ni une autre salle (`salles_se_chevauchent`) et touche par un bord la salle
  ou une partie déjà admise (`partie_detachee` sinon). Entre deux rectangles d'une même salle, aucun mur ; la salle
  s'ouvre, se fouille et se découvre d'un bloc. Carte produite : `salles[i].parties` `[{x, y, largeur, hauteur}]`
  (absente d'une salle rectangulaire, et de toute carte générée), lue par `App\Partie\Salles` — `rectangles()`,
  `contientCase()`, `cases()`, le seul test « case dans une salle ». `GET /etat` la publie dans `carte.salles[]`.
- **`notes`** (facultative, lot K3) : voir « Notes de quête » plus bas.
- **Clés réservées à un lot ultérieur** : il n'y en a plus. `regles` est entrée au lot S1, `suite` au lot K5i ; le
  code `cle_pas_encore_prise`, qui n'avait plus rien à refuser, est RETIRÉ (2026-11-16, choix écrit : un code de refus
  qu'aucune règle ne produit est une clé décorative). Une clé hors du format est `cle_inconnue`.
- **Coordonnées** : entiers. Une coordonnée **négative** tombe hors du plateau (`hors_plateau`) ; un non-entier est un
  `type_invalide`.
- **Pas de refus en cascade** : une clé obligatoire absente (ou un plateau sans liste de salles) fait refuser CETTE clé,
  mais ne fait pas paraître fermées toutes les cases ni inconnues toutes les salles qui en dépendent.
- **Une position** (`mobilier`, `monstres`, `pieges`, `terrain`, `depart`, `portes`, `blocs`) est dans le plateau, et :
  - `monstres`, `pieges`, `terrain`, `mobilier` : jamais dans une **salle fermée** (`dans_salle_fermee`) ;
  - `blocs` : sur une **case de couloir**, c'est-à-dire hors de toute salle, ouverte ou non (`bloc_hors_couloir`) ;
  - `depart` : dans l'**intérieur** d'une salle **ouverte**, le bloc 2×2 entier (`depart_invalide` si le départ tombe dans
    une salle fermée ; `depart_hors_salle` sinon, couloir compris — lot K2). Une **porte** d'entrée peut, elle, être dans
    un couloir (voir « Accès d'une quête ») ;
  - `portes` : sur une case d'une salle **ouverte**, et le côté `cote` mène à une case voisine qui n'est **pas** dans
    la même salle (`porte_sans_bord` sinon). Une porte entre deux salles ouvertes qui se touchent est valide. Le côté
    donne sur la **roche** (`porte_dans_la_roche`) quand la case voisine est dans une salle fermée — voir la géométrie
    ci-dessous.
- Le **footprint** d'un meuble (`largeur`×`hauteur` du catalogue, tourné) et les **doublons** de case sont contrôlés depuis
  le lot K2 (`mobilier_hors_salle`, `case_partagee`) : décisions prises là, voir « Géométrie » ci-dessous.
- **Récompense** : `or` entier ≥ 0 ; `partage` parmi `groupe` et `par_heros`.

### Géométrie : des salles qui se touchent, des murs en arêtes (2026-11-14, `docs/plan-murs-en-aretes.md`)

René, 2026-11-14 : « si on veut respecter le plateau, il faudrait que les portes entre deux salles ne soient pas une
case mais le bord commun entre deux cases ». La géométrie du lot K2 (une salle entourée d'un anneau de cases de mur)
est **remplacée** pour les quêtes construites.

- Une salle du plateau `{id, x, y, l, h}` est **exactement ses cases**. Il n'y a pas d'anneau de murs : deux salles
  peuvent **se toucher**, et une salle peut toucher le bord du plateau. Deux salles ne se chevauchent pas
  (`salles_se_chevauchent`).
- Est **couloir** toute case du plateau qui n'est dans aucune salle. Une salle **fermée** (absente de
  `salles_ouvertes`) est de la roche.
- Une **porte** `{x, y, cote, type}` est le **bord** de la case `(x, y)` d'une salle ouverte, du côté `cote` — le bord
  commun de cette case et de sa voisine. La voisine doit être du sol : un couloir, ou une case d'une autre salle
  ouverte. Sinon : `porte_sans_bord` (elle reste dans la même salle, ou sort du plateau), `porte_dans_la_roche` (elle
  donne sur une salle fermée). Deux portes sur un même bord : `case_partagee`.

**Carte produite** (`CarteConstruite::produire()`) :

- `cases` : `'s'` pour les salles ouvertes et le couloir, `'m'` pour les salles fermées et les blocs. **Aucun mur
  n'est une case.**
- **`murs`** : `[{x, y, cote}]`, de la forme des portes — le mur sépare la case `(x, y)` de sa voisine **est** (`e`) ou
  **sud** (`s`). C'est le pourtour de chaque salle ouverte, là où il donne sur du sol et où aucune porte n'est posée.
  Un mur commun à deux salles n'est écrit qu'une fois. `AssembleurCarte` rend `murs: []` : une carte générée garde ses
  murs en cases, et les deux producteurs rendent les mêmes clés.
- `salles[]` : le rectangle moteur d'une salle est exactement ses cases (`x, y, largeur: l, hauteur: h`).
- `portes[]` : l'arête moteur de la porte — côté `n` → `{x, y: y-1, cote: 's'}` ; `s` → `{x, y, cote: 's'}` ;
  `e` → `{x, y, cote: 'e'}` ; `o` → `{x: x-1, y, cote: 'e'}` — avec **`arete: true`** : la porte n'a **pas de case
  d'embrasure** (`Grille::porteSurArete()`).

**Dans le moteur** (`App\Partie\Grille`) : un mur en arête et une porte close passent par le MÊME test,
`areteBloquee()` — le pas, la ligne de vue, les rayons, les poussées. En diagonale, la vue passe un coin de mur
ouvert et s'arrête sur un coin fermé. Traverser la Pierre franchit un mur en arête. Une porte sur une arête se
propose à l'ouverture quand le héros se tient sur l'une de ses **deux cases** (`MoteurPortes::portesAdjacentes()`).
Une carte **sans** `murs` (toute carte générée, toute carte d'avant) n'est pas touchée.

**État publié** (`GET /etat`, `.groupe.etat`) :

- **`carte.murs`** : `[{x, y, cote}]`, les murs visibles — un mur est publié quand l'une de ses deux cases est sortie
  du brouillard. Un passage secret **non trouvé** posé sur une arête y figure comme un mur ordinaire.
- **`carte.portes[]`** : une porte sur une arête porte **`arete: true`** et **`embrasure: null`** ; l'écran la dessine
  à cheval sur le bord est ou sud de sa case `(x, y)`. Une porte d'une carte à murs en cases garde `embrasure: {x, y}`.
- Le **brouillard** s'arrête aux murs en arêtes comme aux portes closes.

**Jonctions (`carte.aretes`, 2026-11-14).** La carte produite dit quelles salles chaque porte relie, dans la forme de
l'assembleur : `aretes[i] = {a, b, porte_a, porte_b}` (index moteur des salles ; `porte_a` et `porte_b` valent les
coordonnées de l'arête de la porte) et `portes[].jonction = i`, `portes[].boucle = false`. Une porte sur un mur
**partagé** relie ses deux salles ; une porte qui donne sur un **couloir** ne relie que sa propre salle (`a === b`).
C'est ce que lit le sort « ouvrir une porte au choix », qui n'offre que les portes d'une salle découverte.
⚠ Limite assumée : la porte d'une salle encore inconnue, vue depuis le couloir, n'est pas offerte au sort — elle
s'ouvre à la main, au contact. Le moteur ne retient pas quels couloirs ont été vus ; à revoir au lot K5.

### Catalogues — `GET /api/constructeur/catalogues`

```
{
  couches: {
    mobilier: [{slug, nom, emprises: {0: [l, h], 90: [l, h], 180: [l, h], 270: [l, h]}}],   // emprise par rotation, décidée par le serveur
    monstres: [{slug, nom}], pieges: [{slug, nom, coffre}],   // `coffre` (lot E1) : un piège de coffre, posé dans `coffres_pieges`
    terrain: [{slug, nom, paire, glissiere}]   // `paire` : il téléporte vers sa jumelle (K5o) ; `glissiere` (lot E2) : se pose avec une `sortie {x, y}`
  },                                // `monstres` sert aussi à monstre_errant
  classes: [{slug, nom}],           // prerequis_heros
  objets:  [{slug, nom}],           // ce qu'une note de quête peut donner (effet `objet`)
  sorts:   [{slug, nom}],           // 2026-11-20 : ce qu'un profil `vulnerable_uniquement_a` peut nommer à côté des armes
  mercenaires: [{slug, nom}],       // lot K6 : les recrutables (`mercenaires.offerts`)
  captifs: [{slug, nom}],           // 2026-11-20 : les captifs À ESCORTER (`captif`, mode figurine) — ce que `quete.captif.mercenaire` accepte
  sorts_dread: [{slug, nom}],       // lot E1 : les sorts de Dread qu'un profil d'auteur peut donner (`sorts_dread`)
  vocabulaires: {
    rotations: [0, 90, 180, 270], cotes: ["n","e","s","o"], types_porte: ["normale","secrete"],
    partages: ["groupe","par_heros"], types_fin: ["vaincre","drapeau","sortir","ramener"], types_acces: ["escalier","porte"],
    declencheurs_de_note: { <déclencheur>: {cibles: [...], signale_par, libelle} },   // `MotsClesQuete::DECLENCHEURS`
    effets_de_note: { <effet>: {parametres: [...], optionnels: [...], lecteur, libelle} },   // `MotsClesQuete::EFFETS`
    formats_acceptes: [1],
    boites_de_cartes: ["jungles_delthrak", "wizards_of_morcar"],   // lot E1 : `campagne.cartes_tresor`
    capacites_de_profil: ["attaque_diagonale", "deux_sorts_par_tour", "deux_sorts_premier_tour"]   // lot E1
  }
}
```

Le **slug** d'une ligne de catalogue est `Str::slug()` de son nom (`monstres.nom_base`, `mobiliers.nom`, `pieges.nom`,
`terrains.nom`, `classes_heros.nom`). Les tables n'ont **pas** de colonne slug et aucune n'est ajoutée : le calcul vit
dans `App\Partie\Classique\CatalogueConstructeur` (`slug()` et un index slug → ligne par couche). Deux lignes d'une même
couche qui donnent le même slug font échouer l'index (`LogicException`) plutôt que de se départager en silence.

### Résumé d'une campagne (liste et réponse du PUT)

`{slug, titre, auteur, mention, version_format, empreinte, nb_quetes, mise_a_jour, jouable, prerequis_heros}`.

- **`jouable`** (bool, 2026-11-14) : la campagne a au moins une quête — la condition de `POST /api/classique`. La page
  du joueur ne propose pas d'ouvrir un groupe sur une campagne qui ne l'est pas.
- **`prerequis_heros`** : `[{slug, nom}]`, les classes que la campagne exige, avec leur NOM décidé par le serveur
  (le client ne traduit jamais un slug). Elles sont contrôlées au DÉPART de la quête, pas à l'ouverture du groupe.

### Refus — la forme et les codes

Forme : `{chemin, code, message}`. Le **chemin** est pointé depuis la racine : `quetes.0.monstres.2.slug`, `plateau.salles.1.l`,
`""` pour le document entier. Le **message** est en français. Un tableau vide = document valide.

| Code | Quand |
|---|---|
| `cle_inconnue` | Une clé ne figure pas dans le format (nommée dans le message). |
| `cle_manquante` | Une clé obligatoire est absente. |
| `type_invalide` | Un type ne correspond pas (chaîne, entier, liste, objet). |
| `valeur_invalide` | Une valeur hors de l'ensemble permis : titre vide, dimension < 1, `or` < 0, rotation, côté, type de porte, partage, salle de taille < 1. |
| `format_inconnu` | `format` n'est pas 1. |
| `slug_invalide` | Un slug de campagne ou de quête ne suit pas `[a-z0-9-]+`. |
| `slug_en_double` | Deux quêtes portent le même slug. |
| `salle_hors_plateau` | Une salle sort du plateau (ou commence hors de lui). |
| `salle_id_en_double` | Deux salles portent le même id. |
| `salles_se_chevauchent` | Deux salles partagent une case. |
| `salle_inconnue` | `salles_ouvertes` cite un id qui n'est pas une salle du plateau. |
| `catalogue_inconnu` | Un slug de `monstre_errant`, `mobilier`, `monstres`, `pieges` ou `terrain` n'existe pas dans son catalogue (nommé). |
| `classe_inconnue` | Un slug de `prerequis_heros` n'est pas une classe de héros. |
| `hors_plateau` | Une position (ou une coordonnée négative) sort du plateau. |
| `dans_salle_fermee` | `monstres`, `pieges`, `terrain` ou `mobilier` tombe dans une salle fermée. |
| `bloc_hors_couloir` | Un bloc tombe dans une salle, ouverte ou non. |
| `depart_invalide` | `depart` tombe dans une salle fermée. |
| `solo_sans_prerequis` | Lot S1 — `regles.solo` désigne une classe que la campagne n'exige pas (`prerequis_heros`). |
| `porte_sans_bord` | Une porte du donjon n'est pas sur le bord d'une salle ouverte, ou son côté mène hors du plateau ou dans la même salle ; une porte d'ACCÈS (entrée, sortie, fausse sortie) a un côté qui donne sur du sol au lieu du bord du plateau, de la roche ou d'un bloc. |
| `slug_non_concordant` | Le `slug` du document ne vaut pas celui de l'URL (PUT). |
| `empreinte_invalide` | Un fichier importé porte une `empreinte` qui ne correspond pas à son document. |
| `depart_hors_salle` | Lot K2 — le bloc 2×2 d'un escalier n'est pas entièrement dans l'intérieur d'une salle ouverte (couloir compris). Une porte d'accès, elle, peut être dans un couloir (`porte_sans_bord` si son côté donne sur du sol). |
| `porte_dans_la_roche` | La case voisine sur laquelle donne une porte est de la roche : une salle fermée dans cette quête. |
| `mobilier_hors_salle` | Lot K2 — l'emprise d'un meuble, rotation comprise, sort de l'intérieur de sa salle ouverte ; ou, posé dans un couloir (2026-11-20), elle ne reste pas entière dans le couloir. |
| `case_partagee` | Lot K2 — deux éléments sur une même case (couples listés dans « Géométrie »), ou deux portes sur un même bord de case. |
| `cible_inconnue` | Une cible de `fin.cibles`, ou la `porte` / le `monstre` visé par une note, ne désigne rien de posé dans la quête. |
| `cible_de_note_invalide` | Lot K3 — la `cible` d'une note n'a pas exactement une clé, ou pas une de celles que son déclencheur accepte. |
| `drapeau_jamais_pose` | Lot K3 — un drapeau lu par `quand.si_drapeau` ou par une `fin` de type `drapeau` n'est posé par aucune note de la quête. |

### Stockage

Table `campagnes_construites` : `slug` unique, `titre`, `auteur`, `mention`, `document` (JSON, la source complète),
`version_format`, `empreinte`. Table `quetes_construites` : `campagne_construite_id` (cascade), `rang` (1-based, unique
par campagne), `slug`, `titre`, `document` (JSON de la quête). **Les lignes de quêtes sont une projection** du document,
réécrite à chaque enregistrement dans la même transaction. Rien n'est en cache.

### Empreinte et export

`empreinte` = sha256 du document **canonisé** : clés d'objet triées récursivement, listes dans leur ordre, JSON compact
sans échappement d'Unicode ni des barres obliques. L'export est le document **plus** `empreinte` (clé de premier niveau).
Un import (`CampagnesConstruites::importer()`) retire `empreinte` s'il est présent, **la recalcule** sur le reste, et refuse
(`empreinte_invalide`) si elle diffère : un fichier modifié à la main après export doit retirer cette clé. Exporter puis
importer redonne la même empreinte. Un slug de catalogue inconnu dans un fichier importé est refusé en le nommant
(`catalogue_inconnu`).

## Mode classique — première quête jouable (2026-11-14, `docs/plan-mode-classique.md` §7)

Un groupe **classique** (`groupes.mode = "classique"`) joue les quêtes FIXES d'une campagne construite, sans aucun
travail d'IA, et n'est jamais dissous. `groupes.campagne_construite_id` dit laquelle, `groupes.rang_quete` où il en est.

### Ouvrir un groupe — `POST /api/classique` (`auth:joueur`)

`{nom, campagne, personnage_id}` → **201** `{groupe: {id, identifiant, nom, mode: "classique", phase: "hub", campagne,
rang_quete: 1, nb_quetes}}`. `campagne` est le slug d'une campagne construite ; `personnage_id` un héros que le joueur
**possède**, libre, ni doublure ni héros d'arène. **422** : campagne inconnue ou sans quête (`campagne`), héros
introuvable, d'arène ou déjà engagé (`personnage_id`). Aucun job n'est lancé. **Bourse par héros** : l'or du fondateur
reste sur lui ; de même `POST /groupes/{id}/joueurs` ne verse rien au pot commun d'un groupe classique.

### Démarrer — les routes ordinaires

`POST /groupes/{id}/pret` et `POST /groupes/{id}/quetes` démarrent, pour un groupe classique, la quête de son rang par
`App\Partie\Classique\DemarreurQueteConstruite` (un seul aiguillage, `GroupeController::demarrerLaQuete()`) :

- la carte est celle de `CarteConstruite::produire()` ; les monstres sont ceux de l'auteur, à leur case, avec les
  valeurs du catalogue (ni adaptation à la taille du groupe, ni élite), leur nom de catalogue ;
- les héros partent de l'escalier, points de vie au maximum, sorts rechargés ;
- le texte d'`ouverture` de la quête est diffusé en `.narration` ; aucun récit, habillage ni image d'IA ;
- **refus de départ** (422 de `POST /pret`) : groupe sans campagne ; campagne dont toutes les quêtes sont jouées ;
  **prérequis de héros** — une classe de `campagne.prerequis_heros` n'a aucun héros actif dans le groupe
  (« … exige un héros de classe : Barbare. »).

### Les extensions et First Light — lot E1 (2026-11-22)

Relecture des dix derniers livrets (René : « finaliser l'ajout des règles spécifiques aux extensions et à First Light
dans le mode classique »). Ce lot porte ce qui sert à trois livrets ou plus. Mode classique seulement.

- **Monstre errant en plusieurs figures, à profil d'auteur** — `quete.monstre_errant` accepte, en plus d'un slug,
  `{slug, nombre?, nom?, deplacement?, attaque?, defense?, pv_body?, pv_mind?, vulnerable_uniquement_a?,
  invulnerable_casse_arme?, sorts_dread?, capacites?}` (« Wandering Monster in this Quest: 2 Skeletons », F5815 p. 8 ;
  « Arcane Mummy », F9907 p. 15). `nombre` : 1 à 6 (défaut 1). Point de passage : `MonstreErrant::poseDeLaQuete()`.
  La carte « monstre errant » pose la première figure au contact (les huit voisines) et les suivantes « as close as
  possible » (F5815 p. 5, `caseLibreProche()`) ; CHACUNE frappe aussitôt si elle touche le fouilleur. Résultat de la
  fouille : `monstre` (la première, comme avant), `monstres: [{instance_id, nom, x, y}]` (toutes, seulement si
  `nombre` > 1), `frappe_errant` (la première) et `frappes_errants: [attaque_monstre…]` (les suivantes au contact).
  Le défi du Chevalier ne vise que la première. Fil : « 2 Squelettes surgissent du coffre que fouille Albrecht ! ».
- **Or d'une note partagé** — effet `or`, paramètre facultatif `partage` (vocabulaire des récompenses) : `groupe` le
  partage entre les héros vivants de la quête (« Large amounts of gold should be divided among all surviving heroes »,
  F5815 p. 6 ; même règle dans quatre autres livrets ; le reste de la division aux premiers dans l'ordre du tour,
  `Bourses::partager()`), `par_heros` en donne autant à chacun ; absent, il va au héros qui déclenche (comme avant). Le
  résultat de l'effet porte `partage` et `parts` ; le fil dit « Le groupe trouve 600 pièces d'or (Albrecht +300,
  Brunhild +300) » ou « Chaque héros reçoit… ».
- **Coffre piégé de l'auteur** — `quete.coffres_pieges: [{salle, piege?, degats?, toute_la_salle?}]` (« If a hero
  searches for treasure before the trap is disarmed, they lose 2 Body Points », F2847 q. 5, et les dix livrets). Un
  coffre par salle ouverte. `piege` : un piège de coffre du catalogue (`pieges[].coffre`, défaut `piege-de-coffre`) ;
  `degats` : 1 à 10 PV fixes à la place des siens (refusé pour un piège qui lance un sort) ; `toute_la_salle` : chaque
  héros de la salle les subit (`degats` obligatoire). Règle du plateau (`reference/16` §7.3) : la FOUILLE DES PIÈGES de
  la salle le trouve (`coffre_piege_trouve: {nom, salle}` sur le résultat du jet ; « découvre un piège sur le
  coffre ») ; trouvé, il se DÉSAMORCE comme un piège — option `desamorcer_coffre` (`type: desamorcage`,
  `parametres.coffre`, jet partagé `jetDesamorcage()`) ; raté, il se déclenche sur le désamorceur (sauf le nœud
  Désamorçage). FOUILLER LE TRÉSOR avant de l'avoir désamorcé le déclenche : `pieges_declenches: [piege_declenche]` sur
  la fouille (forme `zone` + `cibles` pour toute la salle), le tour du fouilleur s'arrête, puis la fouille rend ce que
  la salle contient. État : `quetes.drapeaux._coffres_pieges` (clé réservée). Point de passage :
  `Classique\CoffresPieges`.
- **Hasard dans une note, et « sinon »** — trois ajouts au vocabulaire fermé (`MotsClesQuete`) :
  - `jet {des?: 1|2, issues: [{de, a, alors: [effets]}]}` : des dés rouges, l'issue dont la plage contient le total joue
    ses effets (plages sans chevauchement, au plus 6 × dés) ; résultat `{faces, total, issue, plage?, effets}` ;
  - `objet_au_hasard {parmi: [slug…] (≥ 2), quantite?}` : tirages SANS remise (« draws a spell scroll card at random ») ;
    résultat `{tirages: [résultat d'objet…]}` ;
  - `objet.sinon: [effets]` : joués à la place quand le groupe a déjà l'objet (« instead finds 550 gold coins ») ;
    résultat `{deja_possede: true, effets}`.
  Un effet composé (`offre`, `jet`) ne s'imbrique jamais dans un autre. À l'écran, les effets imbriqués se saisissent
  en JSON (comme ceux d'une offre), validés par le serveur.
- **Huit déclencheurs de notes** (`MotsClesQuete::DECLENCHEURS`, publiés tels quels) :
  | Déclencheur | Cible | Signalé par |
  |---|---|---|
  | `salle_videe` — la dernière figure de la salle tombe (posée ou non) | `salle` | `MoteurDegats::infligerAMonstreBrut()` |
  | `morts` — toutes les figures désignées sont tombées | `monstres: [index…]` | idem |
  | `tous_entres` — tous les héros debout sont dans la salle | `salle` | `ResolveurTour::signalerEntrees()` |
  | `salle_quittee` — un héros quitte la salle | `salle` | idem |
  | `fin_de_tour` — un héros termine son tour là | `salle` ou `case` | `ResolveurTour::resoudre()` (fermeture du tour) |
  | `piege_declenche` — un piège s'y déclenche (sol, zone, coffre) | `salle` ou `case` | `MoteurPieges::signalerDeclenchement()` |
  | `meuble_detruit` — le meuble posé est détruit | `mobilier: index` | `MoteurMobilier::detruire()` / `infligerDegats()` |
  | `captif_libere` — le captif est libéré | `captif: slug` | `ResolveurTour::resoudreLibererCaptif()` |
  « Une porte vue » n'est pas encore là (il dépend du brouillard des couloirs : seconde passe).
- **Retirer, remplacer** — quatre effets de note : `retirer {monstres: [index]}` (des figures posées quittent le
  plateau : `vaincu` sans case, `habillage.retire` — la colonne n'a pas d'autre état ; ni note de mort ni « salle
  vidée », mais une fin `vaincre` la compte, choix écrit), `retirer_meuble {mobilier}` (le meuble cesse de bloquer,
  `detruit` + `retire`, sans déclencher `meuble_detruit` ; la statue qui s'anime = `retirer_meuble` + `apparition`),
  `murer_porte {porte}` (« the doors close and disappear » : close, verrou `note`, `muree`), `retirer_bloc {x, y}`
  (le bloc tombé par une note, ou celui de l'auteur, redevient du couloir).
- **« S'il porte »** — `quand.si_porte: slug d'objet` : la note ne joue que si le héros qui déclenche a cet objet (sac
  ou main) — « the hero carrying the Moon Charm » (F6646), la Fiole de cristal (G0052). Lu par
  `NotesDeQuete::conditionRemplie()`, comme les drapeaux et le déguisement.
- **État de départ** — `portes[].ouverte: true` (une porte normale, sans verrou, ouverte d'emblée : « the highlighted
  doors are open », F9907 q. 3 ; la salle derrière se révèle quand un héros VOIT une case de l'autre côté,
  `CouloirsVus`), `portes[].revelee: true` (une porte secrète déjà découverte, FL q. 9), et
  `sortie.cachee_jusqua: "drapeau"` (« This exit door only appears once… », G0053 q. 10-13 : tant que le drapeau
  n'est pas posé, `Quete::sortieCachee()` — ni case de sortie, ni option, ni repère publié).
- **Sans restauration** — `regles.sans_restauration: true` : au départ de CETTE quête, le Corps et l'Esprit des héros
  restent ce qu'ils étaient (« not restored when the heroes cross between Quests 11 and 12 », F9907 p. 17) ; les sorts
  reviennent comme au début de toute quête (choix écrit).
- **Captifs** — `captif.echec_si_mort: true` (« If Udren dies…, the heroes fail the quest! », G0053 q. 5) : sa mort fait
  perdre la quête ; SANS lui, un captif mort retire seulement la récompense (Sir Ragnar — corrige l'échec que
  `echouerSiCaptifPerdu()` imposait aussi au classique). `captif.persiste: true` (Sigill, Udren) : vivant en fin de
  quête, il reste allié du groupe, `offert` (aucun entretien ne le congédie) ; SANS lui, il repart avec la quête
  (corrige un Sir Ragnar qui suivait le groupe dans les quêtes suivantes). Effet de note `liberer_captif` (« If the
  Barbarian kills the Dread Warriors, Gothar is freed », F5815 q. 3). Plusieurs captifs dans une même quête : non porté
  (le seul cas, les deux servantes de F7539 q. 2, n'a pas de fiche — « non trouvé »). `Classique\Escorte`.
- **Cartes de trésor d'une extension** — clé de CAMPAGNE `cartes_tresor: [boite]` (vocabulaire
  `DeckFouille::BOITES_DE_CARTES`, publié en `vocabulaires.boites_de_cartes`) : les cartes sourcées de la boîte
  rejoignent le paquet de chaque quête (« Shuffle the treasure cards into the deck », F9907 p. 4 ; Morcar, doc 18 §8),
  celles que le mode RPG ajoute déjà sous le thème. Frozen Horror (6 cartes) et Mage du Miroir (4) : textes absents de
  leurs livrets, non portées.
- **Récompense en objets, et conditionnelle** — `recompense.objets: [{slug, chacun?}]` (« the Elf receives an elven chain
  mail », F7539 q. 1 ; « each hero receives a Ring of Fortitude », G0052) : au premier héros de la quête, dans l'ordre du tour,
  QUI PEUT LA PORTER (lot E4, remarque 9 — voir la section « Remarques de la partie d'essai »), ou à chacun ; `recompense.si_drapeau` (« 300 gold coins if Udren is alive ») : or et objets versés
  seulement si le drapeau est posé (sinon `recompense_perdue`). L'annonce `recompense_quete` porte `objets:
  [{personnage_id, nom, objet}]`.
- **Sorts de Dread et capacités dans le profil d'auteur** (monstre posé, `apparition`, errant) :
  - `sorts_dread: [slug]` — catalogue `sorts_dread` (publié par `GET /constructeur/catalogues`) : REMPLACE le
    répertoire de la fiche (« Vilor knows the following Dread spells », F5815 p. 12). Chaque sort une fois par quête
    (règle générale), le palier ne filtre rien (comme un sorcier nommé), le budget est le nombre de sorts. Lu par
    `MoteurDread::repertoireDe()` et `reinitialiserUsagesInstance()`.
  - `capacites: [nom]` — liste FERMÉE `InstanceMonstre::CAPACITES_DE_PROFIL` : `attaque_diagonale` (« can attack
    diagonally », F9528 q. 4 ; les grands monstres, F5815 p. 6), `deux_sorts_par_tour` (« may cast two spells in a
    single turn »), `deux_sorts_premier_tour` (« on their first turn, they may cast both », G0053 q. 3 et 12). Ajoutées
    à celles de la fiche par `InstanceMonstre::aCapacite()` / `capaciteParametree()`.

### Les règles d'une seule boîte — lot E2 (2026-11-23)

Mode classique seulement ; une règle par livret, sourcée.

**The Frozen Horror (F5815)**
- **Brouillard vivant** — `regles.brouillard_vivant: [id de salle]` (q. 7 D, q. 9 B) : avant toute frappe d'un héros sur
  un monstre de ces salles, un dé de combat ; seul le bouclier blanc touche le vrai monstre, sinon l'attaque se perd
  (zéro dé). Résultat d'attaque : `brouillard: {face, leurre}` ; fil « frappe une illusion de brume ».
  `Classique\BrouillardVivant`, lu par `ResolveurTour::frapper()`.
- **Tunnels de glace** (p. 3 : « Any hero or monster landing on one of these entrances immediately moves to the other
  entrance. After moving…, the turn is over ») : en classique, le passage ne demande plus que la salle d'arrivée soit
  découverte (elle se révèle), et le tour s'arrête.
- **Glissière** — `terrain[].sortie: {x, y}` sur une tuile à sens unique (`couches.terrain[].glissiere`) : « whisked
  away… to the last square of the slide » ; le dé (bouclier blanc = 1 PV) et la fin du tour restent ceux de la tuile.
- **Rebord de crevasse** — `regles.crevasse: [id de salle]` (q. 4 E, 6 G, 8 F) : à la PREMIÈRE case de la salle, et au
  DÉBUT de chaque tour d'un héros qui s'y trouve (crochet du menu, une fois par tour), un dé : bouclier noir = 1 PV puis
  un second dé — bouclier noir = « never to be seen again » (mort définitive, affaires perdues ; en mode Story : à terre
  au bord, décision écrite), sinon retour à la case d'entrée et fin du tour. Annonce `crevasse {nom, faces, issue:
  sauf|ramene|perdu|au_bord}`. `Classique\Crevasse`.
- **Gouffre sans fond** — `pieges[].gouffre: true` sur une fosse qu'on saute (p. 4 : « can be jumped over as a pit, but
  any hero who falls into it is lost for eternity ») : qui y tombe meurt pour de bon, affaires comprises (à terre en
  mode Story). Le déclenchement porte `gouffre: perdu|au_bord`.
- **Arrêter, voler** — effets de note `arreter` (la marche s'arrête sur la case de la note : le piège à monstre errant,
  F5815 p. 5) et `voler {or?}` (de l'or de la bourse du héros qui déclenche, au plus ce qu'il a ; sinon un objet de son
  SAC tiré au hasard — « it cannot be the armor or shield a hero is using, nor the weapon they are wielding », le
  Gremlin de glace, q. 4 B). Le Gremlin qui « disparaît » : `retirer`.
- **Richesses elfiques** — `regles.richesses_des_coffres: N` (*The Mage of the Mirror* p. 5, règle 5 : « If a quest in
  this book does not specifically call out a reward (or lack thereof) for a room containing a treasure chest then the
  first time that room is searched for treasure award that Hero 200 gold coins ») : la PREMIÈRE fouille du trésor d'une
  salle où l'auteur a posé un Coffre, et qu'aucune note `fouille_tresor` ne nomme, verse N pièces à la bourse du
  fouilleur, à la place de la carte. Résultat de fouille `issue: richesses, or: N`. `Classique\RichessesElfiques`.
- **Les figures qui laissent passer les déguisés** — deux capacités de profil d'auteur (`capacites`, *Rise of the Dread
  Moon* q. 2 B, C ; q. 3 D) : `ignore_deguises` (« ignores disguised heroes and remains inactive unless an undisguised
  hero enters their line of sight or they are attacked » : la figure dort comme sur une place publique, où qu'elle
  soit, et une fois éveillée ne cible jamais un héros déguisé) et `retire_au_contact_deguise` (« Remove an inactive
  [figure] from the map if a disguised hero is ever adjacent to them (no action required) » : endormie, elle est retirée
  dès qu'un héros déguisé marche à son contact ; annonce `retrait_au_contact {nom, figure}`).
- **Les portes de *Rise of the Dread Moon*** — `Classique\PortesSpeciales`, sur une porte normale sans verrou ni
  `ouverte` :
  - `portes[].frapper: true` (q. 3 : « the door is locked, and they instead knock on it (no action required)… one combat
    die. Each skull rolled counts as a success… the door is removed from the board ») : verrouillée, elle n'offre que
    `frapper_porte_{x}_{y}_{cote}` (type `frapper_porte`, geste libre). Un dé de combat, crâne = un succès, puis la
    porte est murée. Au seuil (`regles.portes_a_frapper.succes`, 3 par défaut), ou quand il ne reste qu'elle, c'est la
    bonne : elle s'ouvre et pose `regles.portes_a_frapper.drapeau` (la fin de l'auteur). Résultat
    `porte_frappee {nom, bonne, face?, reussi?, succes, seuil}` ; l'état publie `portes[].a_frapper: true`.
  - `portes[].assiegee: {pv, defense, drapeau?}` (q. 8 F : « Monsters are trying to break through this door… 2 Body
    Points and rolls 3 Defend dice ») : au tour du MJ, un monstre éveillé posté sur une case de la porte, qu'aucun héros
    ne touche, la frappe au lieu de jouer — ses crânes contre les boucliers noirs de la porte. À 0, elle s'ouvre
    (`brisee`) et pose `drapeau`. Action `assaut_porte {monstre, faces_attaque, faces_defense, degats, pv_restants,
    pv_max, brisee}` ; l'état publie `portes[].assiegee: {pv, pv_max}`. La récompense « avant qu'ils ne la brisent »
    est une note de l'auteur (`sauf_si_drapeau`).
- **Marché souterrain en quête** — `regles.marche_en_quete: id de salle` (*Rise of the Dread Moon* p. 2, q. 2 G :
  « Zerese, has set up shop here, allowing the heroes immediate access to the Underground Market ») :
  `Classique\MarcheSouterrain`. Dans la salle, le menu offre `ouvrir_etal` ; étal ouvert (marqueur du tour), une option
  `acheter_etal_{objet_id}` par article de l'étal du hub (`PhaseMarche::etal()`, même prix) que la bourse du héros paie et
  que son sac range, `vendre_etal_{inventaire_id}` par ligne revendable (mêmes refus et même prix de revente qu'au hub),
  et `fermer_etal`. Gestes libres ; pas de stock en quête ; chaque héros achète pour lui, de sa bourse. Résultats
  annoncés `acheter_etal {personnage, nom, prix}` et `vendre_etal {…}` ; `ouvrir_etal` / `fermer_etal` sont muets.
- **Le tournoi de World's End** — `quete.tournoi` (*Against the Ogre Horde* q. 1-3, `docs/plan-tournoi-classique.md`) :
  `{camp_heros: [{x, y}], camp_defender: [{x, y}], trophees?: [{x, y}], vagues?: [[{slug, …profil}]]}`. La quête se joue
  avec les règles de combat de l'arène (`Groupe::estEnTournoi()`) : les héros partent de leur tuile, le Defender (les
  `monstres`, dévoilés d'emblée) ouvre le combat, puis les activations alternent ; tuiles trophées face cachée sur les
  cases de l'auteur (`quetes.trophees_arene`, publiées comme à l'arène) ; combattant seul ; un héros tombé est HORS JEU
  jusqu'à la fin de la quête et n'est jamais tué (aucun mode de mort ne joue : « out of play until the end of the
  quest », p. 12) ni relevé. Un coffre (le meuble « Coffre ») se fouille en diagonale aussi et tire la table 2d6 du
  tournoi (`tresor_tournoi`). Le Defender éteint : la vague suivante entre sur la tuile du Defender (annonce
  `vague_tournoi {numero, monstres}`, rang durable `quetes.drapeaux._vague_tournoi`) ; sans vague, la quête est gagnée
  (`tournoi_gagne`, `terminerQuete()`), sans sortie à chercher. Tous les héros à terre : la quête est perdue et se rejoue. Corrigé après
  la campagne d'essai jouée par agents (2026-11-28, `docs/verdict-tournoi-classique-2026-11-28.md`) : chaque figure d'une vague
  est une cible de la fin (`instances_monstres.objectif`), donc `objectif_accompli` reste faux tant qu'une vague reste
  debout ; la lice n'a pas d'escalier (`carte.escalier: null`, comme le hall de l'arène) ; la potion et l'élan du
  Challenger (`trophee_potion`, `trophee_elan`) sont au menu du tournoi classique comme à l'arène ; les choix d'un groupe
  en tournoi passent UN PAR UN (verrou éphémère `choix-tournoi:{groupe}`, attente 15 s au plus) — deux héros ne prennent
  plus la main dans la même seconde. Le verrou vaut aussi pour l'ARÈNE, même code de main partagée (René, 2026-11-28).
- **Les salles qui se lèvent** — `regles.activation_salles: true` (*Against the Ogre Horde* q. 10 : « Zargon may
  activate all the monsters in one or two rooms… one red die. On a roll result of 1-5, one room… 6, two rooms… the door
  is opened. Any monsters in the activated room may move on that turn » ; « If a wandering monster card is drawn, Zargon
  may activate one room »). `Classique\ActivationSalles` : au début de chaque tour du MJ, le dé puis la ou les salles
  encore cachées qui abritent des monstres, tirées au dé parmi les trois dont le CHEMIN depuis un héros debout est le plus
  court (portes comptées ouvertes, murs et passages secrets introuvés barrant ; le livret laisse Zargon choisir — René,
  2026-11-24 : « un hasard… les 3 salles dont le chemin est plus proche ») ; la salle se découvre, ses portes closes s'ouvrent, ses monstres jouent ce tour. Une salle
  ne se lève qu'à 12 pas de chemin au plus d'un héros debout (`ActivationSalles::PORTEE`, René, 2026-11-26 : « une
  limite… si les salles sont vraiment loin »). Moins de
  trois candidates : le dé tire parmi celles qui restent ; une seule, elle se lève sans dé ; un 6 avec une seule salle
  restante n'en lève qu'une. Annonce `salles_activees {de, salles: [{monstres}]}`. AUCUNE salle à portée (toutes trop
  loin, ou toutes levées) : ni dé ni annonce, rien ne se lève ce tour — « Zargon **may** activate », et le livret ne
  pose aucun errant au tour du MJ (René, 2026-11-26 ; la note A pose déjà ses orques à chaque tour). La carte de monstre errant lève UNE salle au lieu de son surgissement (`salles_activees` sur le résultat de
  fouille) ; sans salle à portée, elle redevient un monstre errant ordinaire (« Zargon **may** activate one room » —
  René, 2026-11-26).
 (*Against the Ogre Horde* q. 8) — terrain « Abîme sans fond » (catalogue, réservé
  au classique : `MoteurTerrain::RESERVES_AU_CLASSIQUE`), qui bloque la marche : personne n'y entre de lui-même et le
  moteur ne pousse aucune figure sur une case qui bloque, donc « immediately plunges to their death » n'a rien à résoudre
  (décision écrite) ; le pont, ce sont les cases laissées sans abîme. `regles.receptacle_objets: [{x, y}]` : les cases où
  l'on JETTE un objet. Un héros sur l'une d'elles ou à son contact, qui porte un objet qu'une note attend (déclencheur
  `objet_jete`, cible `objet: slug`), reçoit l'option `jeter_objet_quete_{inventaire_id}` (action) : l'objet quitte son
  sac, la note joue. Résultat `objet_jete {nom, objet}`. L'« Anneau de Puissance de Festral » est un objet de quête du
  catalogue (comme la clé de laiton). Le héros « consumed by Dread » de la Fosse (sous *Dominate*) n'est pas porté : la
  Fosse est faite d'abîme, on n'y entre pas (décision écrite).
 (*Against the Ogre Horde* p. 4, q. 4 B, q. 7 A) — `pieges[].zone: [{x, y}]` sur un
  piège à zone (`effet.zone_lames`, exigée pour lui, refusée ailleurs) : les cases qu'elle balaie, celles de la carte de
  quête (`MoteurPieges::declencherZone()`). `pieges[].par_note: true` : aucune case foulée ne déclenche le piège
  (« It cannot be activated in any other way »). Effet de note `declencher_piege {x, y}` : le piège de la case se
  déclenche (`MoteurPieges::declencherParNote()`), annoncé comme tout déclenchement — la porte qui active la lame
  (`ouverture_porte` → `declencher_piege`), le coffre qui la déclenche (`fouille_tresor` → `declencher_piege`). La palette
  publie `pieges[].zone_lames` (la forme verticale de la fiche) : l'écran pose la zone par défaut, debout ou couchée.
- **Le tour du MJ dans les couloirs, la salle tenue** (*Against the Ogre Horde* q. 6 B, q. 5 C) — déclencheur
  `heros_au_tour_du_mj` (cible `salle` ou `cases: [{x, y}]`) : au début du tour du MJ, signalé pour CHAQUE héros debout
  sur le plateau, qui en est « celui qui déclenche » (« If a hero is in any of these corridors during Zargon's turn,
  they must roll one red die » : `heros_au_tour_du_mj` → `jet`). Condition de note `quand.si_sans_monstre: id de salle` :
  aucune figure active dans cette salle (« be the sole occupants of the room for one hero's full turn » :
  `fin_de_tour` dans la salle + `si_sans_monstre` → `ouvrir_porte: sortie`, la sortie verrouillée `note`).
- **Planque** — `regles.planque: id de salle` (*Rise of the Dread Moon* p. 7, « Hideouts ») : `Classique\Planque`.
  - UNE fouille du trésor par quête, tous héros confondus (menu et résolveur : `fouilleFermee()`) ;
  - une carte de monstre errant ou de danger tirée là ne joue pas et retourne sous le paquet : issue de fouille
    `planque {carte_ignoree: errant|piege}` ;
  - l'option `soin_planque` (action, une fois par quête et par héros, dans la planque, un point perdu) lance un dé
    rouge : résultat `soin_planque {jet, corps?, esprit?, a_repartir?}`. Une seule répartition possible se joue
    aussitôt ; sinon le menu publie `repartir_planque_{corps}` (type `repartir_planque`, geste libre,
    `parametres: {corps, esprit}`) — la liste de `Planque::repartitions()` (aucune ne rend moins qu'une autre sur les
    deux jauges), revalidée à la résolution. Le jet attend en base (`quetes.drapeaux._planque`).
  - « Safe from threats » n'ajoute rien d'autre (décision écrite).
- **Monstres renforcés** — `regles.bonus_attaque_monstres: N` (*Rise of the Dread Moon* q. 7, 9, 10 : « Dread Moon
  empowerment—monsters in this quest roll one additional Attack die ») : un effet global de quête de faction `*`
  (`EffetsGlobauxQuete::TOUS`), établi au départ, annoncé et publié comme celui d'une créature (`effets_globaux`,
  source `regle_de_quete`) ; lu au contact (`attaqueEffective()`) ET à distance (`attaqueDistanceEffective()`), avant le
  plafond de l'état de choc.
- **Le miroir à sens unique** (*The Mage of the Mirror* q. 9-10, « Silvermane's Lair ») — **pas de réglage neuf**, une
  décision écrite : le livret dit « the two quests use different parts of the gameboard, leave the Quest 9 rooms set
  up » et « the heroes move back and forth between these two quests ». Les deux moitiés sont SIMULTANÉES, là où
  `quete.double` (*The Frozen Horror*) est séquentiel (tous les héros passent, puis bascule). Elles s'écrivent donc en
  UNE quête : les salles des deux cartes ouvertes ; le miroir noirci par une note (`entree` près du miroir, `si_drapeau`
  du lunarium → `drapeau`), la traversée par une note `entree` sur la case du miroir (`si_drapeau` → `teleporter` vers
  G, `une_fois: false`) ; les trappes E-K par la « Trappe de téléportation » du catalogue (une paire) ; la fin combinée
  (Sinestra vaincue ET Millandriel trouvée) par deux drapeaux croisés vers un drapeau de fin.
- **Porte cachée** — `portes[].cachee: true` sur une porte secrète (F5815 q. 5 C : « This door does not appear until the
  doors marked "B" have disappeared… even if the heroes walk right past it ») : ni la fouille des portes secrètes, ni
  une potion, ni la clairvoyance ne la trouvent ; seul l'effet `reveler_porte` d'une note la révèle. Incompatible avec
  `revelee`. La salle qui se scelle (q. 5 B) s'écrit `tous_entres` → `murer_porte` (portes B) + `reveler_porte` (C).
- **Stalactite, Hache balancière** — deux pièges du catalogue (F5815 p. 6, sans tuile), réservés au classique
  (`MoteurPieges::RESERVES_AU_CLASSIQUE` : jamais tirés par le donjon généré). La Stalactite : 1 PV au premier héros,
  usage unique. La Hache : 2 dés de combat sans défense, 1 PV par crâne ; `effet.reste_arme` la laisse armée et visible
  (`detecte`) après chaque déclenchement, jusqu'au désamorçage. Les deux portent **`effet.marche_continue`** (René,
  2026-11-29) : leur texte ne dit pas « their turn immediately ends », contrairement aux trois pièges de sol du jeu de base
  (*First Light* p. 10) — le héros blessé poursuit sa marche jusqu'à sa destination et garde son tour (sauf s'il tombe, il
  s'arrête là). Le déclenchement publié porte `marche_continue: true` ; lu par `MoteurPieges::controlerChemin()`.
- **Monstres errants** — effet de note `errants` : les errants de la quête (`quete.errant`) surgissent autour du héros
  qui déclenche et frappent aussitôt, par le même surgissement que la carte de fouille
  (`ResolveurTour::surgissementErrant()`) ; chaque frappe s'annonce `attaque_monstre`, le tour du héros continue. Le
  **piège à monstre errant** (F5815 p. 6 : « the hero must stop… The monsters immediately attack… not detected when a
  hero searches for traps », une seule fois, jamais par un monstre) s'écrit donc en note : `entree` sur la case →
  `arreter` + `errants`.
- **Reddition** — profil d'auteur `se_rend: {objet?}` (q. 1 B, l'Arbalétrier) : attaquée AU CONTACT, la figure se rend
  sans être blessée, quitte le plateau (comme `retirer`) et laisse l'objet à l'attaquant. Résultat :
  `reddition_auteur: {nom, objet}` ; fil « se rend et s'enfuit, laissant l'arbalète à Albrecht ».

### Ce que les livrets demandaient encore (René, 2026-11-20 — « les livrets sont maîtres en mode classique »)

Relecture des trois campagnes construites contre leurs livrets. Mode classique seulement.

- **Porte de sortie verrouillée** — `quete.sortie.verrou` (sur une sortie `type: "porte"` seulement ; un escalier :
  `valeur_invalide`) : le vocabulaire des portes (`note`, `cle`, `pierre`, `condition`), figé au départ dans
  `quetes.acces.sortie.verrou` + `deverrouillee` (état durable). Point de passage : `Classique\VerrouDeSortie`.
  `note` : scellée, rien n'est offert ; l'effet de note `ouvrir_porte` accepte **`porte: "sortie"`** (refusé sur une
  sortie sans verrou) et l'ouvre pour tous. `cle` : « Quitter le donjon » n'est offert qu'au porteur de l'objet.
  `condition` : CHAQUE héros qui veut passer lance les dés (*Kellar's Keep* q. 9) — le libellé de l'option dit le jet
  (« Quitter le donjon par la porte de sortie (2 dés rouges, total au plus égal à ton Esprit actuel (4)) ») ; réussi, ce
  héros sort (`sortie_en_personne.jet`) ; raté, résultat `{type: "sortie_verrouillee", verrou, faces, total, valeur,
  attribut, comparaison, reussi: false}` et son tour s'achève. `pierre` : deux crânes sur les dés d'attaque de base la
  forcent pour tous ; raté, `sortie_verrouillee` (`cranes`), à retenter. `carte.acces[]` d'une sortie encore verrouillée :
  `libelle` « Porte de sortie — verrouillée ».
- **Meuble dans un couloir** — un meuble peut se poser hors de toute salle si TOUTE son emprise est du couloir, dans le
  plateau (`mobilier_hors_salle` sinon) ; un bloc le refuse (`case_partagee`). Carte produite : `mobilier[].salle: null`.
  Il se fouille au contact comme en salle ; il est visible quand sa case l'est.
- **Figure inactive** — un monstre posé porte `inactif: true` (rien d'autre : `type_invalide`) : il ne bouge ni
  n'attaque, et aucune attaque ne l'atteint (`MoteurDormants::estIntouchable()`), tant qu'une note ne l'a pas éveillé.
  **Effet `eveiller` `{monstres: [index…]}`** : des monstres posés `inactif` (`valeur_invalide` sinon ; liste vide
  refusée) ; annonce `monstre_s_eveille` (`cause: "note"`) ; ils jouent à la phase suivante du MJ. Lecteur
  `NotesDeQuete::effetEveiller()` → `MoteurDormants::eveillerParNote()`.
- **Le captif à escorter** — `quete.captif` `{mercenaire, x, y}` (facultatif) : un captif du catalogue des mercenaires
  (`captif`, mode figurine — `valeur_invalide` sinon), sur une case où une figure peut paraître. Point de passage
  `Classique\Escorte`. Au départ il attend à sa case (`groupe_mercenaires.etat: captif`, `quetes.captif_mercenaire_id`) ;
  un héros au contact le libère (`liberer_captif`, le geste du mode RPG) et il devient SON allié, joué après lui. Fin
  **`ramener`** : accepte une `charge` OU un `captif` (`cle_manquante` sans l'un ni l'autre). Avec un captif, la quête est
  gagnée quand le dernier héros debout sort, ramené ou non ; on constate alors s'il se tient VIVANT sur une case de
  sortie (drapeau réservé `_captif_ramene`), et la récompense (`recompense`) n'est versée que s'il l'est (livret de base
  q. 2 : « must be moved back to the stairs alive in order for the heroes to collect the reward ») — sinon annonce
  `{type: "recompense_perdue", raison: "captif"}`. Catalogue : **Sir Ragnar (livret de base)** (défense 2, Corps 2,
  Esprit non trouvé → 0, attaque 0 : « may not attack »), réservé au classique (`Mercenaire::RESERVES_AU_CLASSIQUE` :
  jamais tiré par une mission « secourir » du RPG). Depuis le 2026-11-27, **Sigill** (`sigill`) et **Udren** (`udren`),
  les orques alliés de *Spirit Queen's Torment* (q. 3 et 5), réservés au classique eux aussi : le livret les fait jouer
  par la figurine de l'Orque sans leur donner d'autres valeurs, d'où les stats de l'Orque du jeu de base (déplacement 8,
  attaque 3, défense 2, Corps 1, Esprit 2).
- **Un allié qui marche à un dé rouge** — capacité de mercenaire `deplacement_un_de_rouge` : sa vitesse est UN dé tiré une
  fois par round, gardé en colonne (`groupe_mercenaires.deplacement_tire`, remis à `null` à l'ouverture du round) ;
  `GroupeMercenaire::vitesse()`, lu par le menu (`parametres.portee`), les destinations, l'approche et le résolveur.
  **Un allié sans dé d'attaque** (`attaque: 0`) n'a pas d'option `attaquer_allie`, et le résolveur refuse l'attaque.
- **Trois meubles des livrets** au catalogue, réservés aux campagnes construites (`MoteurMobilier::RESERVES_AU_CLASSIQUE`) :
  `table-du-sorcier` (3×2), `chevalet-de-torture` (3×2), `cercueil` (2×1, la fouille du tombeau — *Witch Lord* p. 4 :
  « The four coffins may be used as tombs »).

### Notes de quête — `quete.notes` (lot K3, 2026-11-15)

Ce que le plateau appelle les notes du livret : **quand** tel événement se produit, **alors** tels effets s'appliquent.
Vocabulaire FERMÉ, `App\Engine\MotsClesQuete`, publié tel quel par `GET /constructeur/catalogues` ; lecteur unique,
`App\Partie\Classique\NotesDeQuete` — les coutures du moteur ne font que lui SIGNALER un événement.

```
notes: [{
  repere:  texte non vide (40 car. au plus) — la lettre de la note sur le plan de l'auteur,
  quand:   { declencheur, cible: { UNE clé }, si_drapeau?: nom },
  alors:   [ { effet, …paramètres } ],        // au moins un, joués dans l'ordre
  une_fois?: bool                              // défaut true
}]
```

| Déclencheur | `cible` | Signalé quand |
|---|---|---|
| `fouille_tresor` | `{salle: id}` | un héros fouille le trésor de la salle |
| `entree` | `{salle: id}` ou `{case: {x, y}}` | un héros ENTRE dans la salle (la case d'avant n'en était pas), ou passe sur la case — même sans s'y arrêter, le trajet d'une marche compte |
| `ouverture_porte` | `{porte: index dans quete.portes}` | la porte est ouverte |
| `mort` | `{monstre: index dans quete.monstres}` | la figure POSÉE par l'auteur tombe (jamais un errant ni une apparition) |
| `tour_du_mj` | `{tour: N}` (entier ≥ 1) | le tour du maître du jeu commence (avant le premier monstre), à partir du N-ième de la quête : une fois au N-ième (`une_fois` par défaut), ou à chacun à partir du N-ième (`une_fois: false`). Aucun héros ne déclenche (lot K5a) |
| `fouille_zone` | `{salle: id}` | un héros RÉUSSIT la fouille de la zone (pièges et portes secrètes) dans la salle. La note REMPLACE ce que le jet aurait révélé — rien n'est trouvé que ce que la note dit (résultat imposé : « rien », ou `reveler_porte` d'UNE porte) ; `resultat.issue = "note"`, `resultat.notes = [repères]`. Un jet raté ne trouve rien, note ou pas (lot K5g) |

| Effet | Paramètres | Ce qui se passe |
|---|---|---|
| `texte` | `texte` | lu à la table (bandeau du maître du jeu) et gardé au journal |
| `or` | `or` ≥ 1 | à la bourse du héros qui déclenche (`Bourses`) ; sans héros déclencheur, partagé |
| `objet` | `slug` (catalogue `objets`), `quantite?` ≥ 1 | dans le sac du héros qui déclenche, même plein (butin de quête) |
| `apparition` | `monstres: [{slug, x, y}]` | figures révélées sur les cases écrites, ou la plus proche si la case est prise |
| `degats` | `body` ≥ 1 | points de Corps perdus par le héros qui déclenche (`MoteurDegats`) |
| `drapeau` | `nom`, `campagne?` (booléen) | pose un drapeau de quête (`quetes.drapeaux`), relu par `si_drapeau` ou par la fin ; avec `campagne: true`, un drapeau de CAMPAGNE (`groupes.drapeaux_campagne`, lot K5h) qui survit à la quête et se lit dans les suivantes |
| `ouvrir_porte` | `porte` (index dans `quete.portes`) | la porte s'ouvre, quel que soit son verrou, et les salles qu'elle borde se révèlent comme à une ouverture à la main ; déjà ouverte, rien (lot K5a) |
| `bloc` | `x`, `y` | un bloc de pierre tombe sur la case : elle bloque le passage et la vue jusqu'à la fin de la quête (le même obstacle que la chute de blocs). Ne tombe que sur une case LIBRE — une figure, un meuble ou un bloc déjà là : rien ne tombe, et l'annonce le dit (lot K5b) |
| `reveler_porte` | `porte` (index dans `quete.portes`) | la porte SECRÈTE est révélée à tous : elle devient une porte close ordinaire. Une porte déjà connue : rien (lot K5b) |
| `teleporter` | `x`, `y` | le héros qui déclenche est emporté sur la case (ou la plus proche libre, comme une apparition), et la salle d'arrivée se révèle (fil : « Albrecht disparaît, et reparaît ailleurs »). Sans héros déclencheur (tour du MJ, mort d'une figure) ou sans case libre : rien, et l'annonce le dit. Un héros téléporté pendant une marche ne déclenche plus les cases suivantes de son trajet (lot K5f) |

- **La fouille** : une salle dont une note attend CETTE fouille rend ce que la note dit — `resultat.issue = "note"`,
  `resultat.notes = [repères]` — et **aucune carte de trésor n'est tirée**. Sans note, la salle pioche dans le paquet
  de trésor du plateau (24 cartes, `DeckFouille::PAQUET_DE_TRESOR`, mélangé au départ) ; sa carte « monstre errant »
  fait sortir `quete.monstre_errant`, ou rien si la quête n'en désigne pas.
- **Une fois** : marquée jouée (`quetes.notes_jouees`) AVANT ses effets ; une note `une_fois: false` tire à chaque fois.
- **Annonce** : chaque note jouée est un événement `{type: "note_de_quete", repere, declencheur, personnage, effets:
  [{effet, …}]}` (fil de jeu : une ligne par effet ; le drapeau ne se raconte pas).
- **Figé au départ** : `quetes.document_construit` garde le document de la quête tel qu'il était à son démarrage ; une
  campagne corrigée pendant la partie ne change pas les notes des héros déjà dans le donjon.

### Portes verrouillées — `portes[].verrou` (lot K5a, 2026-11-16)

Les verrous que le moteur joue déjà sur une carte générée (`MoteurPortes`), offerts à l'auteur. Facultatif, sur une
porte `normale` seulement (`verrou_sur_porte_secrete` sinon). Vocabulaire fermé publié par `GET /constructeur/catalogues`
→ `vocabulaires.verrous_de_porte` et `vocabulaires.conditions_de_porte`.

| `verrou` | Ce qui l'ouvre | Sur la carte |
|---|---|---|
| `{type: "note"}` | **rien qu'un héros puisse faire** : seul l'effet de note `ouvrir_porte` l'ouvre (« la porte que seul le maître du jeu ouvre ») | `etat: "verrouillee"`, `verrou: "note"` (cadenas) |
| `{type: "cle", objet: slug}` | un héros au contact qui porte cet objet du catalogue `objets` (`slug_inconnu` sinon) : option « Ouvrir la porte (clé) ». L'objet se donne par une note (`objet`) | `etat: "verrouillee"`, `verrou: "cle"` |
| `{type: "pierre"}` | porte de pierre : les dés d'attaque DE BASE du héros, deux crânes l'ouvrent (option « Forcer la porte de pierre ») | `etat: "fermee"`, `verrou: "pierre"` |
| `{type: "condition", condition}` | `condition` ∈ `porte_verrouillee` (deux dés rouges, total sous le Corps de départ) ou `porte_de_l_est` (deux dés, au plus l'Esprit actuel ; un seul pour le Nain) ; un échec finit le tour | `etat: "fermee"`, `verrou: "condition"` |

- Une porte verrouillée bloque le passage et la vue comme toute porte close. Un HÉROS qui l'ouvre — à la main, à la
  clé, par la force — signale `ouverture_porte` aux notes ; l'ouverture PAR une note ne signale rien (une note n'en
  déclenche pas une autre, et deux notes ne peuvent pas s'ouvrir l'une l'autre en boucle).
- `quetes.tours_mj` (entier, 0 au départ) compte les tours du maître du jeu commencés ; c'est lui que `tour_du_mj` lit.

### Drapeaux de campagne — l'état reporté d'une quête à l'autre (lot K5h, 2026-11-16)

Plan §2.5 C4. L'effet `drapeau` accepte **`campagne: true`** : le drapeau est posé sur le GROUPE
(`groupes.drapeaux_campagne`, objet `{nom: true}` comme `quetes.drapeaux`, `null` au départ) et non sur la quête ; il reste posé d'une quête à
l'autre. **Un seul lecteur** : `Quete::aDrapeau(nom)` regarde les drapeaux de la quête, PUIS ceux de la campagne — `si_drapeau`
d'une note et la fin `drapeau` voient donc les deux. Validation : un `si_drapeau` (ou une fin `drapeau`) est accepté si
le drapeau est posé par une note de CETTE quête, ou posé `campagne: true` par une note d'une quête PRÉCÉDENTE
(`drapeau_jamais_pose` sinon). Choisir une campagne (`PUT /groupes/{id}/campagne`) efface les drapeaux de campagne :
ils appartiennent à une partie de cette campagne.

### Campagne ramifiée — `quete.suite` (lot K5i, 2026-11-16)

Plan §2.5 C2 (*Jungles of Delthrak*) : la quête suivante dépend d'un résultat. `quete.suite` (facultative) est une liste
d'EMBRANCHEMENTS lus dans l'ordre à la VICTOIRE de la quête : `[{quete: slug, si_drapeau?: nom} | {fin: true,
si_drapeau?: nom}]`. Le premier dont le drapeau est posé (`Quete::aDrapeau()` : quête ou campagne), ou qui n'en demande
pas, décide : `quete` → le groupe passe à cette quête (`rang_quete` = son rang) ; `fin` → la campagne est finie (le
choix de campagne se rouvre). Aucun embranchement retenu, ou pas de `suite` : la quête suivante dans l'ordre, comme
avant. Une quête perdue ne lit pas `suite`.

- Validation : chaque embranchement a `quete` OU `fin: true`, jamais les deux (`valeur_invalide`) ; `quete` est le slug
  d'une AUTRE quête de la campagne (`cible_inconnue`) ; `si_drapeau` doit être posé par une note de cette quête ou « de
  campagne » par une quête précédente (`drapeau_jamais_pose`) ; un embranchement sans `si_drapeau` doit être le DERNIER
  (`valeur_invalide` : ceux qui le suivraient ne joueraient jamais).
- Point de passage : `FinDeQueteConstruite::rangSuivant()` ; `resultat.quete.classique.rang_suivant` le publie.

### Condition de fin — `quete.fin` (obligatoire)

Trois types. **`sortir`** (2026-11-16, René, après la relecture de *Kellar's Keep* : « find the wooden exit door ») :
`fin: {type: "sortir", libelle}` — trouver la sortie et quitter le donjon. La sortie de la quête (`sortie`, ou l'entrée
quand elle vaut `null`) est ouverte **dès le départ** : l'option `sortir_donjon` est offerte au héros qui s'y tient,
sans autre condition. L'objectif n'est jamais « accompli » en cours de quête (`quete.objectif_accompli: false`, le
bandeau ne ment pas) ; la quête est gagnée quand le dernier héros debout est sorti. `quete.sortie.consigne` : « Trouvez
la porte de sortie et quittez le donjon. » (« l'escalier » pour un escalier ; « Trouvez la sortie et quittez le
donjon. » tant qu'une fausse porte de sortie reste inconnue). `Quete::objectif()` rend `sortir_donjon`.
« Trouver un objet, PUIS sortir » s'écrit avec la fin `drapeau` : la sortie s'ouvre quand la note pose le drapeau. **`drapeau`** (lot K3) : `fin: {type: "drapeau", drapeau: nom, libelle}` — accomplie quand une NOTE a posé
ce drapeau ; c'est ce qui dit « trouver l'objet » (la note de fouille le pose) comme « atteindre ce point » (la note
d'entrée le pose). Le drapeau doit être posé par au moins une note de la quête (`drapeau_jamais_pose` sinon).
`Quete::objectif()` rend alors `drapeau_pose`. **`vaincre`** :
`fin: {type: "vaincre", cibles: [index…], libelle}`. `cibles` désigne des monstres POSÉS de la quête par leur index
dans `monstres` (au moins un, sans doublon — sinon `cible_inconnue`) ; `libelle` est la consigne dite aux joueurs,
écrite par l'auteur. Types offerts : ceux de `App\Models\Quete::OBJECTIFS_CONSTRUITS`, publiés par
`GET /constructeur/catalogues` → `vocabulaires.types_fin`. Au démarrage : `quetes.objectif_construit = {type, libelle}`
et `instances_monstres.objectif = true` sur chaque cible ; `Quete::objectif()` rend `vaincre_cibles`, accompli quand
plus aucune cible n'est active. `EtatGroupe` publie la consigne comme pour tout objectif.

### Fin d'une quête gagnée

`ResolveurTour::terminerQuete()` rend en plus `classique: {rang_suivant, recompense: [{personnage_id, nom, or}]}`
(`null` pour tout autre groupe) : `groupes.rang_quete` avance, **aucune montée de niveau**, et `quete.recompense` est
versée aux **bourses des héros** — `par_heros` : le montant à chacun ; `groupe` : partage égal, le reste de la division
allant une pièce chacun aux premiers héros de l'ordre du tour. Annoncée : `{type: "recompense_quete", quete_id, total,
parts}` (fil de jeu : « Récompense de la quête : 10 pièces d'or (Albrecht +5, Brunehaut +5) »).

### Accès d'une quête — entrer et sortir par un escalier ou par une porte (2026-11-14)

René, 2026-11-14 : « dans certaines extensions ce sont des portes qui font l'entrée et la sortie en quête ». Un ACCÈS
est un **escalier** ou une **porte** (`vocabulaires.types_acces`).

- **`quete.depart`** — l'entrée : `{x, y}` ou `{type: "escalier", x, y}` (coin haut-gauche d'un bloc 2×2, entier dans
  une salle ouverte), ou `{type: "porte", x, y, cote}` (une porte sur le bord `cote` de la case `(x, y)`, qui donne
  hors du plateau — voir plus bas).
- **`quete.sortie`** — obligatoire, nullable : `null` = on sort par où l'on est entré ; sinon un accès de la même forme.
- **Une porte d'accès mène HORS du plateau** (2026-11-16 — *Kellar's Keep* : la porte de fer et la porte de bois sont
  « on the edge of the gameboard »). Une porte d'entrée, de sortie ou une fausse sortie se pose sur une case de salle
  ouverte OU de couloir (René : « la porte de sortie peut aussi être dans un corridor », puis « la porte d'entrée peut
  aussi être sur un mur d'un corridor »), et son côté `cote` donne TOUJOURS sur le bord du plateau, sur de la roche (une
  salle fermée) ou sur un bloc ; un côté qui donne sur du sol — un couloir, une autre salle ouverte — est refusé
  (`porte_sans_bord`). Un **escalier** reste dans une salle ouverte (`depart_hors_salle`).
- **Entrée par une porte de couloir** : `spawn_heros` = la case devant la porte, puis les cases libres du même couloir,
  au plus près en pas. Aucune salle n'est « de départ » : `acces.salle_depart` vaut `null` (`0` sinon — la salle qui
  contient l'entrée), `quetes.salles_decouvertes` démarre vide, aucun monstre n'est vu d'emblée, et le couloir d'entrée
  tient lieu de salle de départ : le brouillard s'ouvre depuis la case de la porte (`Quete::entreeEnCouloir()`).
- Une **porte d'accès mène hors du donjon**. Ce n'est pas une porte du donjon : son mur reste de la roche, elle n'entre
  pas dans `carte.portes`, et rien — la main, une clé, un sort — ne peut l'ouvrir. Le héros entre et sort depuis la
  case `(x, y)` devant elle.
- **Refus** : type inconnu (`valeur_invalide`) ; case dans une salle fermée (`depart_invalide`) ; escalier qui ne tient
  pas dans une salle ouverte (`depart_hors_salle`) ; côté qui reste dans la salle, ou qui donne sur du sol
  (`porte_sans_bord`) ; mur déjà percé par une autre porte, accès qui se recouvrent, meuble ou monstre sur une case
  d'accès (`case_partagee`).
- **Carte produite** : entrée par une porte → `carte.escalier = null`, et `spawn_heros` part de la case devant la
  porte. `CarteConstruite::produire()` rend en plus `acces: {salle_depart, entree, sortie, fausses_sorties}`, chacun `{type, cases, porte}` avec
  `porte = {x, y, cote}` (le bord `cote` de la case `(x, y)`) ; le démarrage le fige dans **`quetes.acces`**.
- **`carte.acces`** (`GET /etat`, `.groupe.etat`) : `[{role, type, libelle, x, y, l, h, cote, symbole_url}]` — une
  entrée par accès que `carte.escalier` ne dessine pas déjà : une porte d'entrée ou de sortie (`x, y` = sa case,
  `cote` ∈ `n | e | s | o` = le bord où l'écran la dessine) et un escalier de sortie distinct de l'entrée (2×2). `role` ∈ `entree | sortie | entree_sortie` ; `libelle` est
  décidé par le serveur (« Porte de sortie »…). ⚠ Sous le **même brouillard** que l'escalier : un accès n'est publié
  que si l'une de ses cases est visible — une porte de sortie dans une salle inconnue n'est pas montrée.

### Les héros attendent HORS DU PLATEAU devant la porte d'entrée (2026-11-16)

René, 2026-11-16 : « respectons la règle hors plateau ». Livret de *Kellar's Keep* (F4543, règles de la boîte) : les
héros n'entrent pas par l'escalier mais par une porte de fer sur le bord du plateau, et « line up outside the door »
au début de la quête.

- **Quand** : une quête CONSTRUITE dont l'entrée (`quete.depart`) est une **porte** (`Quete::entreeHorsPlateau()`).
  Une entrée par escalier ne change pas : les héros partent des marches.
- **Au départ** : chaque héros a sa ligne d'état, **sans case** (`position_x`/`position_y` = `null`). Une ligne sans
  case veut dire « dehors, devant la porte » ; un héros SORTI, lui, n'a plus de ligne. `entites[]` publie `x: null,
  y: null`, `sorti: false` et **`hors_plateau: true`** (`false` partout ailleurs) : la carte ne le pose nulle part, la
  manette dit qu'il attend devant la porte.
- **Son menu** : `entrer_donjon` (type `entree_donjon`, créneau `mouvement`, libellé « Entrer dans le donjon »,
  `parametres: {case: {x, y}, portee}`) et `attendre` (« Terminer le tour »). Rien d'autre : il n'est pas sur le
  plateau. `entrer_donjon` n'est offert que si la case de la porte est LIBRE (aucune figure) et qu'il reste au moins
  une case de déplacement ; sinon il attend son tour suivant — comme la file devant la porte du plateau.
- **Entrer** (`POST choix`, `option_id: entrer_donjon`) : le héros est posé sur la case de la porte, ce qui **coûte
  une case** de son déplacement du tour (lancé à l'ouverture de son tour, comme d'habitude). Le reste de ses points
  reste à jouer : son menu suivant offre « Continuer à se déplacer » depuis cette case. Résultat `{type:
  "entree_donjon", personnage_id, nom, case: {x, y}, deplacement_restant}` (fil : « Albrecht entre dans le donjon par
  la porte d'entrée »). Refus 422 si la case est occupée ou si le héros est déjà sur le plateau.
- Hors plateau, un héros n'est **ni cible, ni obstacle, ni dans une zone** : monstres, sorts, pièges et auras ne lisent
  que les héros qui ont une case. Il reste dans la quête : ordre du tour, fin de quête (« plus personne dans le
  donjon »), défaite (tous tombés) le comptent.

### Le déplacement du mode classique : deux dés rouges, sans base (décision Q1, codée le 2026-11-17)

`docs/plan-mode-classique.md` Q1 : en classique, nos écarts sont retirés — le héros lance **DEUX dés rouges**, sans la
base de sa classe (le mode RPG garde « base + 1d6 », écart voulu de René). Décidé en novembre, jamais codé : relevé par
René le 2026-11-17 (« ne confonds pas le mode RPG et le mode classique »).

- **Point de passage** : `Groupe::socleDeDeplacement(Personnage)` → `{base, des}` — RPG `{base de classe, 1}`, classique
  `{0, 2}`. Lu par les TROIS calculs du jet (le jet du tour, la relance de *Vision du futur*, le repli du résolveur).
- **« Un seul dé rouge »** (armure de plates, état de choc) : au plateau, il RETIRE un des deux dés. En classique, les
  deux dés sont lancés et le DERNIER est barré (le joueur voit ce qu'il aurait eu, comme en RPG) ; en RPG, inchangé, le
  seul dé est barré. Les **Bottes elfiques** ajoutent un dé dans les deux modes. *Unthreatened Movement* : chaque dé
  compte 4, dans les deux modes.
- **`deplacement.des_annules`** (scène `.table.scene` et `detail_deplacement_tour`) : `[bool]`, de la longueur de `des` —
  quels dés sont barrés. La table barre ceux-là, et seulement eux ; `de_annule` reste vrai dès qu'un dé est barré.
  `base` vaut 0 en classique et la phrase `calcul` ne la nomme pas (« dés 3 + 5 = 8 cases »).
- **Évanescence** : au plateau, « 8 or lower on the red movement dice » le sort tient, 9 à 12 il tombe. En classique,
  la somme des dés lancés décide (≥ 9) ; en RPG, inchangé (un d6, rupture à 5+, décision de René du 2026-08-12).

### Mode de mort : Story ou Heroic (lot H1, 2026-11-16)

Plan classique Q2 et Q7. Sources : *Jungles of Delthrak* (F9907 p. 8-9) ; livret de règles de *First Light* (G0978,
« Dead Heroes »).

- **Choix** : `POST /api/classique` accepte `mode_mort` ∈ `story` (défaut) | `heroic` | `standard` (422 sur `mode_mort` sinon) ; la
  réponse et le préambule du groupe (`GET /etat`) publient `groupe.mode_mort`. Une fois pour toutes : rien ne le change
  ensuite. Tous les groupes existants sont `story`.
- **Story** (inchangé) : un héros à 0 Body est à terre, jamais mort ; il regagne 1 Body à l'ouverture d'un round sans
  monstre actif quand un compagnon est debout. **Depuis le 2026-11-19 (lot K6, René)** : si TOUT le groupe est à terre,
  tous meurent (F9907 p. 9 : « If all heroes are incapacitated, then they've died »), comme en Heroic.
- **Standard** (lot K6, 2026-11-19 — `mode_mort: "standard"`, la règle de base, G0978 « Dead Heroes ») : à 0 Body le
  héros MEURT (`heros_mort`), sauf s'il se sauve lui-même — la réaction « Rester debout » (sa potion ou son sort de
  soin) : tant qu'elle lui est offerte, on attend sa réponse ; refusée ou expirée, il meurt. Tranché après chaque action
  d'un héros et au verdict de chute (`MortHeroic::mortsStandard()`) : aucun compagnon ne peut plus le soigner. Pas de
  relèvement par le corps.
- **Heroic** : pas de relèvement par le corps. À l'ouverture du round qui suit sa chute, le héros à terre prend le
  **jeton crâne** (`entites[].crane: true`, annonce `{type: "crane_pose", personnage_id, nom}` — « Brunehaut est au
  seuil de la mort : sans soin avant son prochain tour, c'est la mort ») ; s'il est encore à terre avec le crâne
  à l'ouverture du round suivant, il **meurt** (`{type: "heros_mort", personnage_id, nom}`). Tout soin qui le relève lui
  fait défausser le crâne.
- **La mort est définitive** : `personnages.mort_le` est posé, la ligne du héros n'est jamais supprimée. Le mort sort de
  la quête (plus de ligne d'état) mais reste au groupe jusqu'au retour au hub : `entites[].mort: true`, `sorti: false` ;
  la manette de son joueur montre « {nom} est mort », l'ordre du tour et le fil ; la table, « Mort — hors du jeu ». Il
  ne reçoit aucune récompense. Au hub, il quitte le groupe (pivot inactif) ; son joueur crée un héros neuf et rejoint
  le groupe par son code. `/moi` le publie `mort: true`, `disponible: false` ; fonder ou rejoindre un groupe avec lui :
  422 (« … est mort : créez un nouveau héros pour reprendre votre place »).
- **TPK en Heroic** : tous les héros à terre meurent (« all four heroes die »). Une **reprise** d'instantané
  (`POST /reprise`, `POST /quete/redemarrer`) ne ressuscite personne : les lignes d'état des morts ne sont pas recréées.
- **Les affaires du mort** (lot H1b — « can be picked up by any other hero in the room with you, no action required » ;
  sinon « a nearby monster […] snatches your possessions ») : à sa mort, si un compagnon DEBOUT se tient dans la même
  salle ou le même couloir (la zone de la fouille), ses affaires restent au sol à sa case (`quetes.depouilles`) ;
  sinon elles sont volées et restent sur le mort, hors du jeu (rien n'est supprimé). `heros_mort.affaires` ∈
  `au_sol | volees` (fil : « … est mort — ses affaires restent au sol » / « — seul, ses affaires sont aussitôt
  emportées par un monstre »). Tout héros debout dans cette zone reçoit l'option `ramasser_{id du mort}` (type
  `ramasser_depouille`, créneau `interaction`, « Ramasser les affaires de Brunehaut ») : toutes les pièces qui peuvent
  quitter le mort passent à son sac (une pièce maudite portée reste), son or à sa bourse ; le sac peut déborder.
  Résultat `{type: "depouille_ramassee", personnage_id, nom, mort, objets: [noms], or}`.
- **Relever, en classique** (lot H1c — F9907 p. 8, « another hero can use an action to administer a healing potion to
  an incapacitated hero […] so long as neither hero is adjacent to a monster » ; le mode Story y renvoie) : l'option
  `relever` n'existe plus sans potion (écart du projet, absent du classique — Q1). Une option par potion de SOIN du sac
  (`soin_pv_body` ou `soin_pv_body_de`) que le héros à terre peut boire : `id: relever_{cible}_{inventaire_id}`, type
  `relever`, créneau `action`, `parametres.inventaire_id`, libellé « Faire boire « Potion de soin » à Brunehaut » ;
  aucune si l'un des deux est au contact d'un monstre actif. La potion soigne et relève (le jeton crâne tombe avec).
  Groupes non classiques : inchangé.
- **Le lanceur qui se soigne en mourant** (« Heroic and Story mode only: If a hero spellcaster dies, they can
  immediately heal themselves by casting an available healing spell, regardless of whether they had previously used an
  action ») : déjà tenu par la réaction « Rester debout » (`soin_urgence`), qui offre les sorts de soin disponibles
  quelle que soit l'action du tour.
- **Le héros relevé reprend sa case, ou la plus proche** (René, 2026-11-19 — F9907 p. 8 : « Replace the equipment
  tile with the hero miniature; if they cannot occupy the square they were incapacitated on, place them as close as
  possible to that square »). Un héros à terre ne bloque pas sa case (c'est une tuile d'équipement) ; un mort est
  retiré du plateau. Quand il se relève (potion, sort, relèvement Story, quel que soit le chemin) et qu'une figure
  occupe sa case, il est posé sur la case libre la plus proche (`CaseLibre::proche()`, jamais derrière un mur).
  Classique seulement.
- **Après la mort de héros, et après un TPK** (René, 2026-11-19 : « respecter les règles de Delthrak selon le mode
  choisi » — F9907 p. 9 renvoie au livret de règles : « You may rename your hero and play them as a new character in
  the next quest », et une quête perdue se rejoue, G0978 « Unfinished Quests ») : le groupe n'est jamais dissous et
  garde son rang, la quête perdue se rejoue. Publié, déjà décidé :
  - `/moi` : un héros mort porte **`mort_dans`** `{identifiant, nom}` — le groupe où il est mort (`null` s'il n'en a
    pas). Le roster le montre et propose de rejoindre ce groupe avec un nouveau héros. La clé n'existe que sur un héros
    mort.
  - La manette d'un joueur qui n'a plus de héros dans le groupe (tous ses héros y sont morts) remplace l'erreur 403 par
    « {nom} est mort », le code du groupe et le retour au roster.
  - Au hub, un groupe classique sans héros actif vivant : `depart_possible: false`, `depart_motif` « Tous les héros
    sont morts : chaque joueur crée un nouveau héros et rejoint le groupe avec le code {identifiant}. La quête « … »
    sera rejouée. »
- **Une potion qui ne ferait rien n'est pas offerte** (René, 2026-11-19). En classique, une potion dont l'effet ne
  fait que réparer (soin de Body ou de Mind, retrait d'une condition, rendu d'un poison, sorts rendus, jauges de
  départ) n'apparaît dans `utiliser_objet`, ni pour soi ni pour un voisin (`cibles`), que si l'un de ces effets agirait
  sur le buveur : Body ou Mind sous le maximum, condition portée, sort épuisé. Une potion qui a un autre effet (un
  bonus, un tirage…) reste offerte. Le résolveur refuse la même chose (422 « « Potion de sang de serpent » ne ferait
  rien à Brunehaut. »). Un seul prédicat : `MoteurPotions::sansEffet()`. Groupes non classiques : inchangé.

### Quête solo et spectateurs (lot S1, 2026-11-16)

`docs/plan-mode-classique.md` §6 — *The Frozen Horror*, *The Mage of the Mirror* : certaines quêtes ne se jouent
qu'avec un héros désigné.

- **Format** : `quete.regles` (facultative) = `{solo: classe}`. `regles` n'accepte que `solo` (`cle_inconnue` sinon) ;
  `solo` est une classe du catalogue (`classe_inconnue`) que la campagne EXIGE dans `prerequis_heros`
  (`solo_sans_prerequis` sinon : un groupe sans elle atteindrait une quête qu'il ne peut pas jouer).
- **Au départ** : seul le PREMIER héros actif de cette classe, dans l'ordre du tour, entre (décision écrite : le livret
  nomme « le Barbare », un groupe de deux barbares n'en envoie qu'un). Figé dans **`quetes.participants`** (liste
  d'ids ; `null` = tout le groupe, toute quête sans règle solo). L'ordre du tour du groupe n'est pas renuméroté.
- **Spectateur** : un héros actif du groupe absent de `participants`. Il n'a pas de ligne d'état, donc pas de tour ni de
  menu ; il ne risque rien et ne gagne rien (`quete.recompense` ne va qu'aux participants, comme l'or partagé d'une
  reddition). `entites[]` publie **`spectateur: true`** (`false` sinon) et `sorti: false` ; la manette montre
  « Spectateur — Albrecht joue cette quête seul », la carte et le fil, sans menu ; la table, « Spectateur — ne joue pas
  cette quête » sur sa fiche. Un héros SORTI, lui, est un participant qui a quitté le donjon (`sorti: true`).
- **Constructeur** : « Quête solo » dans la fiche de la quête, parmi les classes exigées par la campagne.

### La réputation et les offres — `recompense.reputation`, effets `reputation`, `offre`, `debloquer_mercenaire` (lot K6, 2026-11-19)

*Rise of the Dread Moon* p. 8 et 11. René : « tout ».
- `groupes.jetons_reputation` (migration `2026_11_19_180000`) : les jetons du GROUPE, publiés `groupe.reputation` (groupe
  classique seulement, au hub comme en quête) ; lecteur unique `Classique\Reputation`.
- `recompense.reputation: n` (≥ 1) : versé à la victoire (« one reputation token at the end of each quest »).
- Effet `reputation {jetons}` (non nul ; jamais sous zéro) ; effet `debloquer_mercenaire {slug}` (un mercenaire OFFERT par
  la campagne — refus `catalogue_inconnu` sinon — devient engageable, `groupes.drapeaux_campagne._mercenaires`).
- Effet `offre {libelle, alors: [effets], cout?: {or?, reputation?}, groupe?}` : l'auteur DÉCLARE un choix ; il devient
  l'option `offre_<i>` (geste libre) de tout héros qui peut payer (or de SA bourse, jetons du groupe). L'accepter paie, joue
  `alors` par les lecteurs des notes (`NotesDeQuete::jouerEffets()`, annoncé sous le repère de la note), et ferme les
  offres du même `groupe` (« choose one elven mercenary to unlock »). Une offre ne déclare pas une autre offre ; les
  drapeaux posés par ses effets comptent comme posés. État en base (`quetes.drapeaux._offres`). Résultat
  `offre_prise`.
- Embauche contre un jeton (régime `debloques`) : `POST /mercenaires {paiement: "jeton"}` — un jeton du groupe au lieu de
  l'or ; le mercenaire reste sans plus rien coûter (« no payment required ») ; `decisions[].payable_par_jeton`
  (décidé par le serveur, la manette affiche le bouton). Un seul mercenaire de chaque type (« More than one of the same
  type of mercenary cannot be hired »).
- **Reporté, nommé** : la vente d'un jeton au marché (« sold between quests for 250 gold coins each, which must
  immediately be used to purchase something […] Any excess gold is lost ») — elle touche au règlement atomique des
  paniers du marché et à son écran.
- Constructeur : réputation de la récompense ; effets `reputation`, `offre` (libellé, coût, groupe, effets en JSON validé
  par le serveur), `debloquer_mercenaire` (parmi les mercenaires de la campagne).

### Les mercenaires d'une campagne classique — `mercenaires` (lot K6, 2026-11-19)

René : « chaque campagne choisit sa règle ». Clé de CAMPAGNE `mercenaires: {regime, offerts: [slug…]}` (refus
`valeur_invalide`, `catalogue_inconnu` — jamais un captif scénarisé ni un allié d'un seul effet) :
- `par_quete` (*The Frozen Horror* p. 6) : engagé pour la prochaine quête, payé de la bourse du recruteur ; au départ de
  la suivante, s'il n'est pas réengagé, il part (`mercenaire_congedie`). Jamais en quête solo (refus au recrutement, et
  aucun allié n'entre dans une quête solo).
- `retenu_moitie` (*Against the Ogre Horde* p. 8) : au départ de chaque nouvelle quête, le recruteur paie la moitié du
  prix, arrondie au-dessous (*Dread Moon* p. 11 : « rounded down » — `mercenaire_retenu`), sinon il part.
- `debloques` (*Rise of the Dread Moon*) : seuls les mercenaires débloqués par une note (lot suivant, avec la
  réputation) sont offerts ; gardés ensuite à moitié prix, comme `retenu_moitie`. Les quatre mercenaires elfes (Striker,
  Glaive, Arbalist, Scout, p. 10-11) ont les mêmes lignes et capacités que l'Estafier, le Fauchard, l'Arbalétrier et
  l'Éclaireur du catalogue (*Frozen Horror*) : la campagne offre ces fiches, sans doublon (choix écrit).
- Ni statut de Gardien, ni plafond ; l'entretien du RPG ne s'applique jamais à un groupe classique. Point de passage
  `Classique\MercenairesCampagne` (lu par `RecrutementHub` et au départ de la quête), colonne
  `groupe_mercenaires.paye_jusqu_au_rang` (migration `2026_11_19_160000`). Les alliés sont posés par `PoseDesAllies`
  (extrait du démarrage RPG, sans changement de règle) ; ceux qui restent dehors suivent leur recruteur par la porte
  d'entrée, et dans une moitié de quête double.
- Publication : `groupe.recrutement_ouvert` vrai seulement si la campagne en offre ; `groupe.recrutement.classique:
  {regime, texte}` (la règle, dite par le serveur) et `decisions[].bourse` (la bourse du héros) — clés absentes au RPG.
  `GET /api/constructeur/catalogues` publie `mercenaires: [{slug, nom}]` (les recrutables).

### Le déguisement et la place publique — `regles.deguisement`, `salles_speciales[].place`, `quand.si_deguise` (lot K6, 2026-11-19)

*Rise of the Dread Moon* (F6646 p. 9 et 4-5). René : équiper une armure interdite fait perdre le déguisement.
- `regles.deguisement: true` : au départ, chaque héros SANS armure interdite prend son jeton
  (`etat_personnage_quete.deguise`, migration `2026_11_19_140000`, publié `entites[].deguise` dans une telle quête
  seulement ; la manette le rappelle). Il le perd en attaquant avec une autre arme que dague, épée courte, hachette ou
  bâton — mains nues permises, artefacts reconnus sous leur nom d'armurerie (`est_une`) —, en lançant un sort, ou en
  ÉQUIPANT une armure autre que casque, brassards ou cape (`deguisement_perdu` au fil, `raison` : `arme`, `sort`,
  `armure`, `rendu`). Option `retirer_deguisement` (geste libre). Lecteur unique `Classique\Deguisement`.
- `salles_speciales[].place: true` : une PLACE PUBLIQUE — ses monstres sont inactifs (`MoteurDormants`, déclencheur
  `vue_non_deguise`) jusqu'à ce qu'on les attaque (`monstre_s_eveille`, cause `attaquee`) ou qu'au tour du MJ un héros
  debout NON déguisé les ait en ligne de vue (cause `vue_non_deguise`). « or active monster » n'est pas porté.
- `quand.si_deguise: true|false` : la note ne joue que si le héros qui la déclenche est (ou n'est pas) déguisé.
- Constructeur : case « Déguisement permis », case « place publique » d'une salle spéciale, « héros déguisé » en note.

### Les salles spéciales — `quete.salles_speciales` (lot K6, R11, 2026-11-19)

René : « quand on assigne une salle spéciale sur le plateau, elle remplace les salles du plateau en dessous pour la
quête ; dans le jeu il faut juste gérer la salle spéciale sans tenir compte des salles qui ne sont pas présentes ». La
place publique (*Dread Moon* : « Any room a plaza is placed over completely will not count as having walls… If it cuts
into other rooms without covering them completely, the boundaries of the plaza will count as walls »), la salle
tournante et la salle du trône (*Witch Lord*), la salle du Gremlin (*Frozen Horror*).
- `quete.salles_speciales: [{id, x, y, l, h}]` — dans le plateau, ids distincts de ceux du plateau, sans chevauchement
  entre elles (refus `salle_id_en_double`, `salle_hors_plateau`, `salles_se_chevauchent`). Toujours OUVERTE (inutile de
  la lister dans `salles_ouvertes`).
- Une salle du plateau qu'elle touche, même en partie, est ABSENTE de la quête : elle ne peut pas être ouverte
  (`salles_se_chevauchent`), son reste est de la roche, et le mur se pose au bord de la salle spéciale. Le moteur ne voit
  qu'une salle de plus (`carte.salles`), jamais deux rectangles superposés ; elle se révèle à l'ouverture de sa porte
  comme toute salle — ce qui couvre « place the tile as soon as a door is opened ».
- Constructeur : « Salles spéciales » dans le bloc des livrets, dessinées en pointillés sur la carte.

### Les glyphes magiques — `quete.glyphes`, `quand.sauf_drapeau` (lot K6, 2026-11-19)

*First Light*, livret de quêtes : q. 6 note D (« The first player to search for traps discovers the arcane glyphs […] If
a hero uses Glyph Key Scroll to destroy the glyphs… »), q. 8 note C (« a Dread glyph carved into a log. Throwing it into
the fireplace quickly burns the glyph and disarms the trap »), p. 6 (*Glyph Key Scroll* : « destroy a discovered magical
glyph, no action required […] no effect on magical glyphs disturbed by looting […] it disappears »).
- `quete.glyphes: [{id, salle, detruit_par: "parchemin" | "cheminee", drapeau}]` — salle ouverte ; « cheminee » exige
  une Cheminée posée dans la salle (refus `salle_inconnue`, `valeur_invalide`).
- DÉCOUVERT par une fouille de la zone réussie dans sa salle (`glyphe_decouvert` au fil) ; DÉTRUIT par l'option
  `detruire_glyphe_<id>` (geste libre, debout dans la salle) — le *Parchemin-clé des glyphes* (catalogue, `tresor`,
  `detruit_glyphe`, objet de quête) est consommé, ou la bûche jetée au feu — ce qui pose `drapeau` (`glyphe_detruit`) ;
  PILLÉ quand le trésor de la salle est fouillé avant : il ne se détruit plus. État en base (`drapeaux._glyphes`),
  lecteur unique `Classique\Glyphes`.
- Les conséquences sont les notes de l'auteur : nouveau `quand.sauf_drapeau` (la note ne joue que si le drapeau n'est
  PAS posé), à côté de `si_drapeau` ; un drapeau de glyphe compte comme posé pour la validation.

### L'obscurité magique — `regles.obscurite_magique` (lot K6, 2026-11-19)

*The Crypt of Perpetual Darkness* (G1798 p. 25, q. 10 note C) : « Any hero who cannot see in magical darkness has -2
combat dice the first and second time they attack, and then they may attack as normal. The monsters here do not suffer
from this effect. » `regles.obscurite_magique: {salle: <id d'une salle ouverte>}` (refus `salle_inconnue` sinon).
Choix écrits par défaut : la case de l'ATTAQUANT dans la salle, jamais moins d'un dé (comme la Fosse), compteur par
héros et par quête (`capacites_utilisees.obscurite_magique`), toute frappe d'un héros (point de passage
`ResolveurTour::frapper()`, lecteur `Classique\ObscuriteMagique`). Le résultat de l'attaque porte `obscurite: 2` quand
le malus a joué (clé absente sinon) ; le fil le dit. La *Crown of Shadows* porte désormais `vision_nocturne` (catalogue
`MotsClesEquipement::VISION_NOCTURNE`, migration `2026_11_19_120000`) : son porteur ne subit rien.

### L'ordre libre — `regles.ordre_libre` (lot K6, 2026-11-19)

*Jungles of Delthrak* (F9907 p. 8-9, règle optionnelle « Order of Play ») : « heroes may decide the order in which they
take their turns in a round […] Zargon takes their turn only after all heroes have taken their turns ». René : à chaque
round. `regles.ordre_libre: true` (refus `type_invalide` sinon) : tout héros debout qui n'a pas joué ce round a la main
(`entites[].a_la_main`), jusqu'à ce que l'un d'eux ENTAME son tour (un pas, un créneau) — il la garde alors seul jusqu'au
bout. La même règle que l'activation de l'arène (`OrdreDuTour::mainPartagee()`), Zargon après tous les héros. Le menu
de chaque héros libre est servi ; le résolveur revalide (`estSonTour()`). Constructeur : case « Ordre libre ».

### Les dégâts convertis en Mind — `regles.degats_en_mind` (lot K6, 2026-11-19)

*Spirit Queen's Torment* q. 8 : « all damage heroes take will affect their Mind Points instead of their Body Points » ;
q. 9 : « all Orcs are still spirits, and the damage they deal is to Mind Points ». René : « tout dégât ».
- `regles.degats_en_mind: true` : tout dégât qu'un héros subit (coups, pièges, poison, sorts de Dread) entame son Mind ;
  `[slug…]` (monstres du catalogue) : seuls les coups de ces monstres. Refus `type_invalide`, `valeur_invalide`,
  `catalogue_inconnu`.
- Le coup se calcule comme d'habitude (dés, réactions, réductions) ; seule la jauge change, au point de passage
  `MoteurDegats::infligerAHeros()` (lecteur `Classique\DegatsEnMind`). Le prix d'une Furie (`sacrifice`) reste en Body.
  Mind à 0 : l'état de choc, jamais une chute.
- Annoncé au départ et publié dans `quete.effets_globaux` (`source: "regle_de_quete"`, `titre: "Esprits"`, `texte`).
- Constructeur : « Dégâts en Esprit » dans le bloc des livrets.

### La quête double — `quete.double` (lot K5p, R10, 2026-11-18)

Source : *The Frozen Horror*, q. 9-10 (*The Heart of Ice*) — « Quests 9 and 10 are actually one double-sized quest
[…] Mind and Body Points are not restored when the heroes cross […] When a hero moves onto the stairway to enter
Quest 10, remove that hero's figure […] they cannot enter Quest 10 until all the heroes have moved onto the stairway.
Once all heroes have moved onto the stairway, remove the Quest 9 setup […] When the heroes return to Quest 9, set out
only room A' until they explore other rooms. Monsters they killed previously do not reappear. » Le jeu est donc
SÉQUENTIEL : jamais deux cartes ouvertes à la fois. (*The Mage of the Mirror* q. 9-10 laisse les deux moitiés posées
sur des parties différentes du plateau : c'est UNE carte, un `teleporter` pour le miroir à sens unique et une paire de
trappes pour le retour — rien de neuf.)

**Format.** Deux entrées de `quetes`, la PREMIÈRE dans l'ordre est la principale :
- principale : `double: {quete: <slug de la seconde>, passage: <accès escalier|porte, format de sortie>}` — le passage
  vers la seconde moitié, en plus de son départ et de sa sortie ;
- seconde : `double: {quete: <slug de la principale>}`. Son `depart` est à la fois l'arrivée et le passage du retour.
  `fin`, `sortie` et `recompense` y valent `null` (la fin, la sortie et la récompense sont celles de la principale) ;
  ni `suite` ni `regles.solo`.
- Refus : `double_invalide` (moitié absente, qui pointe ailleurs, dans le mauvais ordre, ou une seconde moitié visée
  par une `suite`) ; `cle_manquante` sur `double.passage` de la principale ; `valeur_invalide` sur une clé de la seconde
  qui devrait valoir `null`.

**En jeu.** Ordre linéaire et `suite` sautent la seconde moitié : on n'y entre que par le passage.
- Option `passer_double` (« Emprunter le passage : <titre de l'autre moitié> ») : un héros debout, qui n'a pas agi, sur
  une case du passage (`Quete::casesDuPassage()`). Le héros quitte le plateau (`resultat.type: passage_double`,
  `restants`) ; il apparaît dans `entites[]` avec `passe: true` tant que les autres n'ont pas suivi.
- Quand plus aucun héros debout ne reste sur le plateau, la partie BASCULE (`App\Partie\Classique\QueteDouble`) :
  la moitié quittée reste `en_cours` mais n'est plus `quete_courante_id` (une moitié SUSPENDUE : son état ne change
  pas, sa consigne n'est pas rendue) ; l'autre est créée au premier passage (monstres, notes, texte
  d'ouverture) ou reprise ensuite — salles découvertes ramenées à celle de l'arrivée, couloirs vus vidés, monstres
  vivants des autres salles recachés, monstres tués restés morts. Les héros passés y paraissent sur les cases du
  passage, sans restauration de Corps ni d'Esprit, sorts et objets comme ils étaient. `quetes.double_id` relie les deux
  moitiés. Le résultat du dernier passage porte `quete: {etat: "bascule", vers, quete_id, narre}` — `narre` : le texte
  d'ouverture de la moitié créée vient d'être lu à la table (aucune phrase de progression ne le couvre).
- L'objectif (`Quete::objectifAccompli()`), les drapeaux (`Quete::aDrapeau()`), la récompense et la suite sont lus sur
  la PRINCIPALE ; la fin ou l'échec de l'une clôt l'autre. Rejouer une quête double perdue repart de la principale.
- Mode classique seulement (une quête générée n'a pas de `double`).

### Ce qu'il fallait aux livrets — lots K5l à K5o (2026-11-18)

Ajouts au format d'une quête construite, tous FACULTATIFS, nés de la saisie des trois campagnes des livrets (quêtes
citées en commentaire dans le code). Mode classique seulement : chaque lecteur passe par `Quete::estConstruite()`, par
`documentConstruit()` ou par `habillage.profil_quete`, que seule une quête construite pose.

- **K5l, déclencheur `dernier_heros_passe`** (D6), cible `case` : signalé quand chaque héros debout ET sur le plateau a
  foulé la case et qu'aucun ne s'y tient plus — un `bloc` posé en effet tombe derrière le groupe sans écraser personne.
  Passages retenus dans `quetes.drapeaux._passages` (clé réservée ; un nom de drapeau d'auteur n'est jamais une liste).
- **K5m, profil de monstre d'auteur** (R9) sur un monstre posé ou une `apparition` : `nom`, `deplacement`, `attaque`,
  `defense`, `pv_body`, `pv_mind`, `vulnerable_uniquement_a` (slugs d'objets OU de sorts — catalogue `sorts`, depuis
  le 2026-11-20 : seules ces armes et ces sorts de dégâts le blessent ; un slug qui désigne les deux est refusé),
  `invulnerable_casse_arme` (invulnérable ; une arme qui le frappe se brise, sauf celles listées) et `fuite {x, y}` (son
  refuge quand il fuit). Les PV sont posés sur l'instance, le reste dans `habillage.nom` / `habillage.profil_quete`, lus
  par `InstanceMonstre::statDeBase()`, `deplacementEffectif()`, `immunitesSorts()`, `casseArmeExemptees()` et
  `MoteurDread::sortDreadFuite()`. Un monstre `deplacement: 0` et `attaque: 0` ne fait rien à son tour.
- **K5n, `regles.primes_monstres` `{slug: or}`** : versée à l'abatteur par `Bourses::verser()`, errants compris ;
  **`regles.portes_teleportation` `{"2".."12": {x, y}}`** : ESSAYER D'OUVRIR une porte (option `ouvrir_porte`) téléporte
  le héros et la porte RESTE CLOSE (René, 2026-11-20) — résultat `{type: "porte_teleporte", porte, total, des, arrivee}` ;
  2d6 désignent la case d'arrivée (1 point de Corps à la figure qui l'occupe), sa marche s'arrête, la salle d'arrivée se
  révèle ; une seule porte par tour (`Quete::porteTeleportationJouee()`, le menu n'en offre plus). Une porte de cette
  quête peut donner sur de la roche (pas de `porte_dans_la_roche`), comme au livret. Une porte qu'une note ouvre
  téléporte aussi celui qui la franchit ; **effet `degats`** : `sur_jet`
  (1d6, sous le seuil le héros esquive) et `avec_casque` (seuil quand il porte un Casque).
- **K5o** : `regles.fouille_piege_un_par_un` (une fouille ne révèle que le piège caché le plus proche, et rien tant
  qu'un piège déjà révélé de la zone reste armé) ; `regles.monstres_pacifies_par_drapeau {slug: drapeau}` (le drapeau
  posé, ces monstres restent immobiles — drapeau posé par une note de la quête ou de campagne, sinon
  `drapeau_jamais_pose`) ; effet **`detruire_objet {slug, toute_la_salle?}`** (E9) ; `toute_la_salle` sur `degats` ;
  `destinations_d6 {"1".."6": {x, y}}` sur `teleporter` ; `nombre_d6` sur `apparition` ; `si_absent_du_groupe` sur
  `objet` ; `quete.dangers` (`{type: "rocher", run: [{x, y}…]}` ≥ 2 cases, `{type: "brume", x, y}`, en couloir
  seulement), joués par `MoteurDanger` ; `paire_id` sur un terrain posé ; **`cachee: true` sur un terrain posé**
  (E5, 2026-11-18, *The Frozen Horror* p. 3 : glace glissante, glissière « posées seulement quand un héros y marche ») :
  la tuile manque à `carte.terrain` tant qu'aucun héros n'a foulé sa case (`drapeaux._passages`) ; son effet joue dès
  ce premier pas. Constructeur : « posée au premier pas » sur l'outil Terrain. Une fouille de salle où un piège a été
  désarmé ne réveille pas ses dormants ; les dormants `attaque_du_groupe` d'un couloir s'éveillent ensemble.
- **Constructeur** (2026-11-18) : bloc « Règles des livrets » de la fiche de quête — profil d'auteur de chaque monstre
  posé (et de chaque apparition d'une note), primes, pacifiés, portes à téléportation (table 2d6 créée pleine), fouille
  de piège un par un, dangers, `paire_id` des seuls terrains où le catalogue publie `paire: true`. Paramètres
  optionnels booléens d'un effet en cases à cocher, `destinations_d6` en table d6.

### Le brouillard des couloirs d'une carte construite (2026-11-17)

René : « respecter le plateau ; une salle s'affiche dès qu'un héros est devant sa porte quand elle est ouverte » —
tranché : les couloirs à VUE, les salles à l'ouverture. `quetes.couloirs_vus` (liste de cases « x,y », `CouloirsVus`)
retient les cases de couloir qu'un héros a eues en ligne de vue (`Grille::ligneDeVue()`, murs en arêtes et portes closes
compris), mises à jour après chaque résolution et au départ de la quête. `carte.cases` ne dévoile d'un couloir que ces
cases — plus tout le couloir derrière une porte ouverte. Saisie et restaurée avec l'instantané. Une quête démarrée avant
(colonne nulle) et toute carte générée (RPG, arène) gardent l'ancien brouillard.

### La charge à porter et à ramener — `quete.charge`, fin `ramener` (lot K5k, R5/F4, 2026-11-17)

Décisions de René (2026-11-17) : le porteur lance **UN** dé de déplacement au lieu de deux ; il agit normalement ; s'il
tombe, un autre héros reprend la charge sur sa case ; la quête est terminée dès que tous les héros encore vivants sont
sortis.

- **Format** : `quete.charge` (facultative) = `{nom, x, y}` — un objet encombrant posé sur une case libre de la carte
  (`nom` : texte non vide, 40 caractères au plus ; la case : dans le plateau, hors salle fermée, ni meuble ni bloc —
  mêmes refus qu'une apparition). Fin **`ramener`** : `fin: {type: "ramener", libelle}` — exige une `charge`
  (`cle_manquante` sinon). La sortie est ouverte dès le départ, comme la fin `sortir`.
- **État** (`quetes.charge`, `App\Partie\Classique\Charge`, point de passage unique) : `{nom, x, y, porteur_id, sortie}`.
- **Ramasser** : option `prendre_charge` (« Prendre : {nom} », interaction LIBRE), offerte au héros DEBOUT qui se tient
  sur la case de la charge ou au contact (`Grille::sontAdjacentes(…, carte:)`) quand elle est au sol ; le résolveur
  revalide. Annonce `charge_prise`.
- **Porter** : le porteur lance un dé de moins — en classique, ses deux dés tombent et le second est barré, raison « Charge :
  {nom} » (même mécanique que l'armure de plates ; les deux ensemble ne barrent qu'un dé).
- **Tomber** : le porteur à terre LÂCHE la charge sur sa case (`EtatPersonnageQuete::booted()`, au passage à `tombe`) ;
  annonce `charge_lachee`.
- **Sortir** : le porteur qui quitte le donjon l'emporte (`sortie: true`). Fin `ramener` : quand le dernier héros debout
  sort, la quête est GAGNÉE si la charge est sortie ; sinon elle est PERDUE (« la charge est restée dans le donjon » :
  le groupe la rejoue), décision écrite.
- **Publié** : `carte.charge = {nom, x, y}` tant qu'elle est au sol (la table la dessine), `entites[].charge = nom` sur
  son porteur ; `null`/absent sinon. Instantané : saisie et restaurée. Mode classique seulement.

### Équipement confisqué — `regles.confiscation` (lot K5j, R4, 2026-11-17)

Source : *Rise of the Dread Moon* (F6646 p. 11) — « All their equipment and valuables have been confiscated », et « Each
hero may search this room to retrieve all their confiscated equipment and valuables ». Décision de René (2026-11-17) :
TOUT est confisqué, comme la source — armes, armures, sac, or. Les sorts restent. Sans arme, le héros frappe avec les dés
de sa classe (1 dé, comme le dit le même livret p. 5 : « A hero with no weapons rolls one Attack die »).

- **Format** : `quete.regles.confiscation: {salle: id}` — une salle OUVERTE de la quête (`salle_inconnue` sinon), où les
  affaires attendent ; pas une salle `sans_fouille` (`valeur_invalide` : on ne pourrait pas les reprendre).
- **Au départ** (`App\Partie\Classique\Confiscation`, point de passage unique) : pour chaque héros qui ENTRE, toutes ses
  lignes d'inventaire et son or passent à la CONSIGNE de la quête (`quetes.consignes`, `{personnage_id: {or, objets:
  [lignes], rendue: false}}`) ; ses caractéristiques de combat sont recalculées. Annoncé (`confiscation`).
- **La reprise** : un héros qui FOUILLE LE TRÉSOR de cette salle reprend SES affaires — `resultat.issue = "consigne"`,
  aucune carte tirée (comme une note). Une fois par héros ; un héros qui a déjà repris les siennes fouille normalement.
- **Jamais perdu** (décision écrite) : à la FIN de la quête, quelle qu'elle soit (gagnée, perdue, retraite, arrêt), tout
  ce qui n'a pas été repris est rendu à son propriétaire (`Quete::booted()`, au changement d'état). La consigne est
  SAISIE et RESTAURÉE avec l'instantané (`Sauvegarde`) : une reprise ne fait ni perdre ni doubler un objet.
- Mode classique seulement : aucune quête RPG ni d'arène n'a de consigne.

### Marché fermé avant une quête — `regles.marche_ferme` (lot K5c, 2026-11-16)

Plan §2.3 R8 (*Rise of the Dread Moon*, *The Frozen Horror* : « marché fermé ou service interdit avant la quête »).
`quete.regles.marche_ferme: true` (booléen ; `false` revient à l'omettre) : tant que CETTE quête est la prochaine du
groupe (`rang_quete`), le marché du hub ne s'ouvre pas. La quête jouée, la règle tombe.

- Point de passage unique : `PhaseMarche::motifFermeture(Groupe)` — lu par `POST /groupes/{id}/marche` (**422**
  `groupe` avec le motif) et publié au hub : **`groupe.marche_ouvert`** (bool) et **`groupe.marche_motif`** (texte ou
  `null`), pour un groupe CLASSIQUE au hub — absentes pour un groupe RPG ou d'arène, dont le payload ne change pas
  (René, 2026-11-17 : la branche du mode classique ne touche ni le RPG ni l'arène). La table masque « Ouvrir le marché »
  et affiche le motif à sa place.
- Motif : « Le marché est fermé avant « {titre de la quête} ». »
- Au même endroit, **`groupe.cloture_ouverte`** (bool, groupe CLASSIQUE au hub seulement) : la clôture est-elle offerte
  (`Groupe::etapeOuverte(EtapesCampagne::CLOTURE)`) ? `false` pour un groupe classique : la table ne montre plus
  « Clôturer » (vu à l'écran le 2026-11-16 : le bouton était offert, la route le refusait).

### Le talisman de Telor — `apprendre_sort_dread`, `esprit`, `remplacer_objet`, `oublier_sorts_dread`, `esprit_d_origine` (lot E2, 2026-11-26)

*Prophecy of Telor* (G0052) : le porteur du Talisman du Savoir apprend Éclair de Chaos (q. 4 D) et Tempête de feu (q. 6 C),
gagne des points d'Esprit (« Gain 1 Mind Point »), porte la malédiction des q. 7 à 10 (« The Remaining Quests », p. 10),
puis l'arène de la q. 10 défait tout (« The bearer is no longer affected by Melar, can no longer cast Dread spells, and
their Mind Points revert to their total before starting this quest pack »). Cinq effets de note, `Classique\TalismanDeTelor`,
deux colonnes DURABLES du héros (`personnages.sorts_dread_appris`, `personnages.esprit_de_livret`) :
- `apprendre_sort_dread {sort}` — slug du catalogue `sorts_dread`, jouable par un héros (`SortsDreadPorteur::jouable()` :
  rayon à dégâts fixes ou sort de salle, sinon `valeur_invalide`). Le héros qui déclenche le garde pour la campagne ;
  `SortsDreadPorteur::entrees()` l'offre (option `lancer_sort_dread`) à côté des sorts d'un objet porté, une fois par quête.
- `esprit {points}` — entier non nul. Le TOTAL d'Esprit du héros qui déclenche bouge (maximum et valeur courante), au-delà
  du maximum de départ (René, 2026-11-26 : « dépasse le maximum ») ; l'écart s'accumule dans `esprit_de_livret`. En mode
  classique, le +1 PM de chaque sort de Dread lancé par un porteur passe par la même règle (mode RPG : plafonné, inchangé).
- `remplacer_objet {slug, par}` — deux objets distincts du catalogue : chez chaque héros de la quête qui possède `slug`, la
  ligne devient `par`, à la même place ; plafonds et dés suivent (`Equipement::apresChangementDeJauges()`). Une note joue
  l'histoire : `Equipement::retirable()` n'est pas interrogé (comme `detruire_objet`).
- `oublier_sorts_dread {}`, `esprit_d_origine {}` — chaque héros de la quête oublie ses sorts appris / revient au total
  d'Esprit d'avant le livret (maximum − écart, valeur courante = ce total, écart remis à 0).
- Fil (`note_de_quete`) : « X apprend le sort de Dread … (une fois par quête) », « X gagne 1 point(s) d'Esprit (total : N) »,
  « X : Talisman du Savoir devient Talisman du Savoir maudit », « X ne peut plus lancer … », « X retrouve son Esprit
  d'avant (N) ».
- Le talisman ordinaire s'enlève en q. 1 à 6 (René, 2026-11-26 : aucune question sur le sujet en ligne, aucune réponse
  officielle) ; le maudit ne s'enlève pas (`inamovible`, déjà au catalogue).

### Le chemin imposé — `regles.chemin_impose`, effet `avancer_sur_chemin` (lot E2, 2026-11-27)

*Prophecy of Telor* q. 6 : « Tell the players that the bearer must go first each turn. […] You move the bearer's miniature
9 squares for the first four turns. Count them out exactly along the path indicated to land on the square matching the
turn number. This uses the bearer's movement, but they may still perform actions. » ; note C : « roll 2 red dice. Move the
hero that number of squares along the path shown ». `Classique\CheminImpose` :
- `regles.chemin_impose {porteur, cases, arrets}` — `porteur` : slug d'objet (le Talisman du Savoir) ; `cases` : le chemin
  dans l'ordre, au moins deux cases du plateau, chacune touchant la précédente par un côté ; `arrets` : des rangs de
  `cases` (à partir de 0 ; l'écran les montre à partir de 1), strictement croissants — l'arrêt du tour 1, du tour 2…
  Refus `valeur_invalide` nommant la case ou l'arrêt fautif.
- Le héros actif qui possède l'objet `porteur` joue EN PREMIER à chaque round (`OrdreDuTour`, ordre fixe ; avec
  `ordre_libre`, lui seul a la main tant qu'il n'a pas joué).
- Au début de son tour N (N = `quetes.tours_mj` + 1), tant que `arrets[N-1]` existe : mené le long du chemin depuis sa case
  (ou depuis la porte d'entrée s'il attend hors du plateau) jusqu'à `cases[arrets[N-1]]` — la dernière case libre avant si
  elle est prise ; une porte close franchie s'ouvre ; la salle d'arrivée se découvre ; les cases foulées signalent leurs
  notes (`entree`) comme une marche. `a_deplace` est posé (le menu n'offre plus « se déplacer »), l'action reste. Une
  fois par tour (`capacites_tour` : `chemin_impose`). Annonce `chemin_impose {nom, tour, cases, x, y}` : « X est entraîné
  le long du chemin : N cases (tour T) — son déplacement est pris, il peut encore agir ».
- Effet de note `avancer_sur_chemin {des}` (1 à 4 ; refusé si la quête n'a pas de chemin) : le héros qui déclenche, s'il
  est sur le chemin, lance les dés et avance du total, borné au bout du chemin ; ses cases ne relancent pas de notes
  (comme `teleporter`). Fil : « X lance 2 dé(s) : 7 — il avance de 6 cases sur le chemin ».

### La métamorphose — effets `metamorphoser`, `rendre_forme` (lot E2, 2026-11-27)

*Prophecy of Telor* q. 5 B : « all other heroes, regardless of where they are, have been turned into Orcs! The bearer is
unaffected. […] They now roll Attack and Defend dice as Orcs. They may still use any armor, weapons, or equipment […] Each
affected hero has 2 Body Points, and may not use any potions, magic, or other items to raise their Body Points above 2.
They may not cast spells. » ; note D : « all heroes are returned to their former selves and restored to their full Body
Points ». `Classique\Metamorphose`, colonne durable `personnages.metamorphose {en, pv_body_max, plafond}` :
- `metamorphoser {en, pv_body, sauf_declencheur?}` — `en` : slug du catalogue `monstres` ; `pv_body` ≥ 1 ;
  `sauf_declencheur: true` épargne le héros qui déclenche (le porteur). Chaque autre héros de la quête : maximum ET
  valeur de Corps à `pv_body` (aucun soin ne le dépasse), dés de BASE du monstre (`Equipement::desDeBase()` — arme et
  armure s'y appliquent comme à la classe), aucun sort (`MoteurSorts::sortsInterdits()`, menu et résolution).
- `rendre_forme {}` — chaque héros changé reprend sa forme : maximum d'avant (plus ce que l'équipement a changé entre-temps),
  Corps plein, dés de sa classe. Le départ de la quête suivante fait de même (décision écrite : le livret rend la forme
  « permanent unless you can find the blue tome », et la sortie de la q. 5 passe par la salle du tome).
- La fiche (`entites[]` de type `heros`, `conditions`) publie en tête une entrée `{nom: "Changé en Orque", duree: 0, description, source:
  "note:metamorphose", effet_source}`. Fil (`note_de_quete`) : « A, B : changé(s) en Orque — ses dés, 2 point(s) de Corps
  au plus, aucun sort » ; « A, B : forme retrouvée, Corps au complet ».

### L'arène sans magie — `salles_speciales[].sans_magie`, déclencheur `tous_aux_portes`, effet `franchir_portes` (lot E2, 2026-11-27)

*Prophecy of Telor* q. 10 G : « This is the arena. It is one big room. Ignore the walls marked. The doors are magically
closed and cannot be opened. When every hero stands at a different doorway […] The doors before you open, and you are forced
forward. […] Move each hero one space forward. […] No spells, artifacts, or equipment may be used in the arena. Spells cast
before entering the arena are lost. Potions and elixirs can be used. »
- `quete.salles_speciales[].sans_magie: true` (`Classique\SalleSansMagie`). Un héros DANS cette salle : aucun sort
  (`MoteurSorts::sortsInterdits()` — sorts de Dread du porteur compris), à mains nues (`Equipement::armesEnMain()` vide,
  `des_attaque`/`des_defense` de sa classe sans aucune pièce portée — recalculés à chaque pas, et au départ de la quête
  suivante), « Utiliser un objet » réduit aux consommables non activables (potions, élixirs). En y entrant, les buffs de
  SORTS qu'il porte tombent (`MoteurSorts::purgerBuffsDeSorts()`), annonce `magie_dissipee {nom, sorts}` : « X entre dans
  une salle sans magie : Peau de Pierre se dissipe(nt) ». Les plafonds de Corps et d'Esprit des pièces portées ne bougent
  pas (décision écrite).
- Déclencheur `tous_aux_portes`, cible `{portes: [index]}` (au moins une, des portes de la quête) : après chaque pas d'un
  héros, chaque héros debout sur le plateau se tient sur une case de l'une des portes désignées (`Grille::casesPorte()`),
  chacun à une porte différente (`ResolveurTour::portesDesHeros()`).
- Effet `franchir_portes {portes: [index]}` : chaque héros debout sur une case de l'une de ces portes passe sur l'autre case,
  si elle est libre ; la salle se découvre ; ce pas ne relance pas de notes (comme `teleporter`). Fil : « A, B : poussé(s)
  d'un pas, à travers la porte ». Les portes s'ouvrent par `ouvrir_porte` (verrou `note`), écrit avant dans la même note.

### La Flamme de Zargon — capacité de profil `flamme_de_zargon` (lot E2, 2026-11-27)

*Prophecy of Telor* q. 13 : « They attack and defend as normal, but have no Body Points. When a monster summoned by Zargon's
Flame is hit, regardless of how many Body Points of damage are dealt, Zargon calls out any two numbers 1-6 and rolls 1 red
die. If the roll result matches one of the numbers called, the monster is unharmed. If not, it is consumed by flame and
defeated. If a hero casts Water of Healing on any monster affected by Zargon's Flame, that monster is hit and cannot roll
Defend dice. Zargon may only call out one die number to stop that monster from being consumed by flame. »
- `monstres[].capacites: ["flamme_de_zargon"]` (et l'errant, une apparition) — `InstanceMonstre::CAPACITES_DE_PROFIL`,
  `Classique\FlammeDeZargon`. Au point de passage des dégâts d'un monstre (`MoteurDegats::infligerAMonstre()`), tout coup
  qui PORTE (dégâts > 0, défense déjà jouée) : Zargon — le moteur — annonce deux chiffres distincts tirés au dé, puis lance un
  dé rouge ; un chiffre annoncé : épargnée, 0 dégât ; sinon consumée (dégâts portés à ses PV : la mort suit son chemin
  ordinaire). Annonce `flamme_de_zargon {nom, nombres, de, epargne, eau}` : « Flamme de Zargon : Zargon annonce 2 ou 5, le
  dé donne 3 — X est consumée par les flammes ».
- L'Eau de Guérison (`FlammeDeZargon::SORT`) : une figure flambante, en vue, rejoint SES cibles (`MoteurSorts::ciblesLegales()`,
  liste blanche relue par le résolveur) ; lancée sur elle, elle la touche sans dés de défense (`eau_de_guerison`), UN seul
  chiffre annoncé. Fil du sort : « X lance Eau de Guérison sur Y : la flamme vacille », puis l'annonce de la flamme.
- Les PV du profil n'ont plus d'effet sur l'issue (« no Body Points ») ; `pv_body` reste ≥ 1 à la validation.

### La quête à étages — `quete.etages` (lot E2, 2026-11-27)

*Prophecy of Telor* q. 3 : « There are twelve levels. In this quest, only use the center room. The heroes begin each level
on the stairway tile. […] They must clear the level of all monsters before they can move back onto the stairwell and up to
the next level. Once all heroes are back on the stairwell, reset the room for the next level. » `Classique\Etages` :
- `quete.etages {escalier: [{x, y}…], niveaux: [{titre, monstres?, mobilier?, pieges?, notes?}…]}` — les niveaux SUIVANTS (le
  premier est la quête elle-même). Chaque niveau est validé comme la quête dont il remplace ces quatre couches
  (`ValidationCampagne::etageEnQuete()`, point de passage unique, validation et moteur) : ses refus portent son chemin
  (`quetes.N.etages.niveaux.K.monstres.0.slug`…). `escalier` : au moins une case ; `niveaux` : au moins un. Une quête à
  étages ne finit pas sur `vaincre` (les figures changent d'un étage à l'autre) — `valeur_invalide` sur `fin.type`.
- En jeu : quand un héros REMONTE sur une case de l'escalier (il n'y était pas), que plus aucune figure active ne se tient
  sur le plateau et que tous les héros debout sont sur l'escalier, l'étage suivant se pose : les meubles et pièges de
  l'étage d'avant quittent la grille, ceux du niveau arrivent ; ses monstres sont posés, vus d'emblée ; le document de la
  quête prend ses couches (ses notes remplacent les précédentes et rejouent à neuf) ; les fouilles de trésor de la salle de
  l'escalier s'effacent. L'index d'un monstre posé se compte dès le premier de l'étage (`NotesDeQuete::figuresPosees()`).
  État durable : `quetes.drapeaux._etage {numero, premier_id}`.
- Annonce `etage {numero, total, titre}` : « Étage 4 sur 12 : The Storeroom — la salle se transforme, de nouveaux
  adversaires se dressent ».
- Écart écrit : « Heroes must move off the stairway tile before they can perform any actions » n'est pas joué.
- Écran : « Quête à étages » (bloc des livrets) — l'escalier, puis un titre par étage et ses quatre couches en JSON, de la
  même forme que celles de la quête.

### L'invocation de Melar — déclencheur `fardeau_rate`, effet `invoquer` (lot E2, 2026-11-27)

*Prophecy of Telor* q. 7 à 10 : « The Talisman Bearer's Burden remains active during this quest. If the bearer of the
talisman fails this dice roll, Melar may immediately cast Summon Orcs. The summoned monsters are controlled by Zargon as
usual. Melar may only cast this spell once per quest. » ; q. 11 E : « The summoned Orcs may be placed in any vacant square
in the room. »
- Déclencheur **`fardeau_rate`**, cible `{objet: slug}` : le porteur de cet objet vient de rater son jet de fardeau
  (`MoteurFardeau::debutDeTour()`, après l'annonce du jet). Le héros qui déclenche est le porteur. `une_fois` (par défaut)
  tient le « once per quest » ; le « may » est tranché : Zargon lance toujours.
- Effet **`invoquer {sort, x?, y?}`** : un sort de Dread d'invocation (`MoteurDread::invocationPure()` : une table ou un
  renfort fixe, jamais une réanimation — `valeur_invalide` sinon), lancé sans figure. La table du sort tire les figures
  (`MoteurDread::invoquerPres()`, mêmes tirage et pose que le sort d'une figure) ; elles surgissent au plus près de la case
  `{x, y}` si elle est donnée (x et y ensemble, `valeur_invalide` sinon), sinon du héros qui déclenche (`CaseLibre::proche()`,
  jamais derrière un mur, rayon 3 au plus : une figure sans place ne paraît pas). Elles jouent au tour de Zargon.
- Annonce, dans la note : « Sort de Dread : Invocation d'orques (dé : 4) — surgissent : 4 Orque ».
- Catalogue publié : `vocabulaires.sorts_d_invocation` (slugs) — l'écran ne propose que ceux-là pour `invoquer`.

### La zone hors du plateau — `regles.reserve_hors_plateau`, effet `en_reserve` (lot E2, 2026-11-27)

*Prophecy of Telor* q. 2 : « Zargon, for the remainder of the quest, at the start of each of your turns, place 2 Goblins and
1 Orc to the side of the board in the area marked B. Treat area B as a normal room. Heroes cannot enter into it or attack
monsters in area B. If a hero stands on the square marked C, you may attack them. » `Classique\ReserveHorsPlateau` :
- `regles.reserve_hors_plateau {x, y}` : la case C, AU BORD du plateau (`valeur_invalide` sinon), jouable (ni salle fermée,
  ni meuble, ni bloc).
- Effet **`en_reserve {monstres: [{slug, nombre?, …profil}]}`** (la forme de l'errant ; au moins une figure ;
  `valeur_invalide` si la quête n'a pas de zone) : les figures rejoignent la zone. Ce sont des instances sans case, à l'état
  `reserve` : aucune lecture des figures actives ne les voit — ni cible, ni contact, ni salle vidée, ni fin sur `vaincre`.
  Le livret : une note `tour_du_mj {tour: 1}`, `une_fois: false`, `si_drapeau` posé par la note A.
- Au tour de Zargon, APRÈS les figures du plateau (`ResolveurTour::jouerLaReserve()`, jamais en arène) : un héros debout sur
  la case C est frappé par UNE figure de la zone (la frappe ordinaire, `attaque_monstre`) ; sinon, tant que la case est
  libre, la première figure de la zone y entre (annonce `reserve_entree {monstre, instance_id, x, y, restants}` : « Gobelin
  surgit de la zone hors du plateau (2 attendent encore) ») puis joue son tour.
- Écart écrit : la figure qui entre ne dépense pas le pas qui la sépare de la zone.
- Donjon vidé (plus aucune figure active) : le tour de Zargon se joue quand même dans une quête à zone, et dans toute quête
  construite dont une note attend le prochain tour du MJ (`NotesDeQuete::attend()`) — avant ce lot, ni la zone ni la note
  `tour_du_mj` ne jouaient une fois le plateau vidé (`ResolveurTour::jouerFinDeRound()`).
- Note : « 2 Gobelin, 1 Orque arrivent dans la zone hors du plateau (6 y attendent) ».
- Payload : `carte.reserve {x, y, noms}` (quête à zone seulement) ; la table pose une pastille « +N » sur la case C.

### La salle en contrebas — `regles.salle_en_contrebas`, option `saut_contrebas` (lot E2, 2026-11-27)

*Prophecy of Telor* q. 9 C : « This room is sunken down and can only be accessed by a hero or monster moving on the stairs.
Treat the stairs as a single square on which only one miniature may be placed at a time. Any miniature on a gallery square
can see any miniature in the altar room and vice versa. A hero may jump into the room below but loses 1 Body Point. »
`Classique\SalleEnContrebas` :
- `regles.salle_en_contrebas {salle, galerie: [{x, y, l, h}…]}` : une salle ouverte de la quête (`salle_inconnue` sinon) ;
  au moins un rectangle de galerie, dans le plateau (`hors_plateau`), hors de la salle (`valeur_invalide`).
- L'escalier n'a pas de clé : c'est une porte OUVERTE que l'auteur pose entre la case de l'escalier et la galerie — le seul
  passage ; une case ne porte qu'une figure.
- La vue : la carte de la quête porte `grille.vues_croisees: [[cases de la galerie], [cases de la salle]]`
  (`CarteConstruite`), lue par `Grille::depuisCarte()` → `voirEntre()` : toute case de l'une voit toute case de l'autre,
  murs et figures compris (l'ombre garde le dessus). Le contact, lui, reste coupé par le mur : on ne frappe pas d'en haut.
- Option de menu **`saut_contrebas`** (créneau `mouvement`), `id: sauter_contrebas_{x}_{y}`, `parametres.case {x, y}` : un héros
  debout sur la galerie, mouvement du tour libre, une case LIBRE de la salle qui touche la sienne par un côté
  (`SalleEnContrebas::sauts()`, relu par le résolveur — 422 sinon). Il s'y pose, son mouvement du tour est pris, il perd 1 PV
  de Corps (`MoteurDegats::SOURCE_SAUT_CONTREBAS`) ; à 0, il tombe. L'action reste. Annonce `saut_contrebas {nom, x, y,
  pv_body_perdus, tombe}` : « Albrecht saute dans la salle en contrebas et perd 1 point(s) de Corps ».
- Écart écrit : le saut prend tout le déplacement du tour, comme la descente dans une fosse. Les monstres ne sautent pas.

### Les gestes de quête — `quete.gestes`, option `geste_de_quete`, effet `soigner` (lot E2, 2026-11-27)

*Spirit Queen's Torment* q. 8 B : « The fireplace glows with spectral blue flames. Any hero can spend an action here to
restore all of their lost Mind Points. Each hero can benefit from this effect only once. » ; q. 7 D : trois gemmes dans
l'ordre de l'arc-en-ciel, « If done incorrectly, bolts of lightning strike each hero, inflicting 2 Body Points of damage. »
`Classique\GestesDeQuete` :
- `quete.gestes[]` : `{libelle, salle, par_heros?, si_drapeau?, sauf_drapeau?, alors | choix: [{libelle, alors}…]}` — une salle
  ouverte (`salle_inconnue`) ; `alors` OU `choix` (au moins deux), jamais les deux ni aucun (`valeur_invalide`) ; pas d'`offre`
  dedans. Les drapeaux qu'ils posent valent pour les notes ; leurs `si_drapeau`/`sauf_drapeau` doivent être posés quelque part
  (`drapeau_jamais_pose`).
- Menu : une option par geste (ou par choix), `id: geste_{i}` / `geste_{i}_{k}`, `type: geste_de_quete`, `parametres {geste,
  choix}`, libellé « {libelle} » ou « {libelle} : {libelle du choix} ». Offerte à un héros debout DANS la salle, qui n'a pas agi
  (créneau `action`) ; `par_heros` : une fois par héros ; `si_drapeau` / `sauf_drapeau` : la disponibilité. Le résolveur
  relit la liste (422 sinon). État : `quetes.drapeaux._gestes {index: [personnage_id…]}`.
- Les effets se jouent comme ceux d'une note (`NotesDeQuete::jouerEffets()`, repère « geste »). Annonce `geste_de_quete {nom,
  libelle, note}` : « Albrecht — Se réchauffer au feu spectral », puis les lignes de la note.
- L'énigme : un `choix` par ordre ; le bon pose un drapeau, que le geste lit en `sauf_drapeau` ; les mauvais frappent
  (`degats {body: 2, tous_les_heros: true}`). Réessai permis (René, 2026-11-27) : chaque essai est une action.
- Effet **`soigner {body?, mind?}`** : un nombre (≥ 1) ou `tout`, au moins l'un des deux ; jamais au-delà du maximum.
  Ligne : « Albrecht récupère 3 point(s) d'Esprit ».
- `degats.tous_les_heros: true` : chaque héros debout de la quête, où qu'il soit.

### Le rappel de la Reine — capacité de profil `rappelable`, option `rappel_figure`, déclencheur `figure_apaisee` (lot E2, 2026-11-27)

*Spirit Queen's Torment* q. 14 C : « if a hero wants to remind her of her past as Nelath or shake her from her servitude to
Zargon they may use their action to do so. That hero rolls 1 combat die. On a shield, the Spirit Queen is affected by the
message and takes 1 Mind Point of damage. If the queen is reduced to 0 Mind Points in this manner, she breaks the
enchantment […] and thanks the heroes for saving her before fading into glimmering light. » `Classique\RappelDeLaReine` :
- `monstres[].capacites: ["rappelable"]` (et l'apparition) — `InstanceMonstre::CAPACITES_DE_PROFIL`.
- Option **`rappel_figure`** (créneau `action`), `id: rappeler_{instance}`, `parametres.cible_id` : une par figure rappelable,
  active, que le héros VOIT (`ligneDeVue`, le livret ne donne pas de portée). Le résolveur relit la liste (422 sinon).
- Un dé de combat : tout BOUCLIER, blanc ou noir (René, 2026-11-27), ôte 1 point d'Esprit ; un crâne, rien. À 0, la figure
  quitte le plateau à l'état `vaincu` (elle compte pour une fin `vaincre`), `habillage.apaisee: true`, et le déclencheur
  **`figure_apaisee`** (cible `{monstre: index}`) joue la note de l'auteur.
- Annonce `rappel_figure {nom, figure, instance_id, face, touche, mind_restant, apaisee}` : « Albrecht rappelle à La Reine
  des Esprits son passé (bouclier noir) : elle perd 1 point d'Esprit (2 restant(s)) » ; à 0 : « … elle brise l'enchantement
  de Zargon, remercie les héros et s'efface, apaisée ».

### L'apnée — `regles.apnee`, `regles.des_deplacement_bonus`, l'Orbe bleue (lot E2, 2026-11-27)

*Spirit Queen's Torment* q. 11 : « Inform the heroes they are holding their breath. They should mark each turn that passes on
their sheet, and if seven turns pass without finding a source of air, they die! » ; note A : « An orb allows the hero to
breathe underwater. […] The orbs lose their enchantment once this quest is complete. » ; q. 8 : « heroes can breathe water
and each roll 1 additional movement die ». `Classique\Apnee` :
- `regles.apnee {tours}` (≥ 1). Au début du tour d'un héros debout sur le plateau (crochet du fardeau, `MenuMoteur`) : s'il
  porte un objet `respire_sous_l_eau` (sac compris), rien ; sinon son compteur avance (`quetes.drapeaux._apnee`) et la table
  l'annonce (`apnee {nom, personnage_id, tour, max, noye}` : « Albrecht retient son souffle — tour 3 sur 7 »). Au tour qui
  dépasse `tours`, il se noie (« … n'a plus d'air : il se noie ») : il meurt (`MortHeroic::mourir()`), en mode Story il
  tombe. Seuls les tours sans orbe comptent, cumulés ; hors plateau, rien ne compte.
- Objet **Orbe bleue** (`ObjetSeeder`, boîte `spirit_queen`) : `respire_sous_l_eau`, `objet_de_quete` (retirée du sac en fin de
  quête), `hors_marche`, aucun prix (⚠ non trouvé). La note A la donne (`objet {slug: orbe-bleue, quantite: 4}`) ; un héros en
  donne une à un compagnon par l'échange ordinaire.
- `regles.des_deplacement_bonus` (1 ou 2) : des dés rouges de plus au jet de déplacement du mode classique
  (`Groupe::socleDeDeplacement()`, le point de passage du jet).

### La Fiole d'onguent — `protection_salle_dangereuse` (lot E2, 2026-11-27)

*Spirit Queen's Torment* q. 13 B : « A vial protects a hero from the next 2 Body Points of damage they would take from a
furnace. » Objet **Fiole d'onguent** (`ObjetSeeder`, boîte `spirit_queen`, hors marché, aucun prix — ⚠ non trouvé) :
`protection_salle_dangereuse`, `charges: 2`. Dans `ResolveurTour::salleDangereuseFrappe()`, chaque point de dégâts d'une salle
dangereuse dépense d'abord une charge d'une pièce protectrice (`MoteurCharges` : la pile passe à la fiole suivante) ; le reste
touche le Corps. L'annonce `salle_dangereuse` porte `absorbes` (absent à 0) : « … : rien, le dé montre un crâne ; l'onguent
absorbe 1 point(s) ». La note B la donne (`objet {slug: fiole-donguent, quantite: 4}`), l'échange ordinaire la partage.

### Le captif caché — `captif.cache`, option `recherche_captif` (lot E2, 2026-11-27)

*Spirit Queen's Torment* q. 5 : « they may use an action to search for Udren in any room where an Orc is present. This action
is similar to searching for secret doors but may be done during combat and will identify Udren if she is present. » ; note D :
« Udren is forced to fight the heroes with the Goblins […] If Udren is killed before the special action to search for the
Orc ally is taken, the heroes fail the quest! If a hero takes that special action, however, Udren identifies herself […]
Udren joins the heroes as an ally, controlled by the hero who identified her. » `Classique\Escorte` :
- `captif {mercenaire, cache, echec_si_mort?, persiste?}` : `cache` est l'index du monstre posé qui le figure (un orque, sans
  `nom` pour garder le secret) ; ni `x` ni `y` alors. Le captif attend sans case (état `captif`).
- Option **`recherche_captif`** (créneau `action`), `id: chercher_captif`, libellé « Chercher Udren dans cette salle » : un
  héros debout dans une salle où se tient une figure active et vue de la MÊME espèce que la figure cachée (`nom_base`) — en
  plein combat aussi. Le résolveur relit la même règle (422 sinon).
- Présente dans la salle : sa figure quitte le plateau sans compter pour tombée (`habillage.retire`), le captif prend sa case et
  devient l'allié de ce héros (`captif_libere` joue). Sinon, rien. Annonce `recherche_captif {nom, captif, trouve}` :
  « Albrecht trouve Udren parmi les monstres ; l'allié se fait connaître et rejoint les héros » / « … : personne de ce nom
  dans cette salle ».
- Sa figure TOMBÉE avant l'identification fait échouer la quête (`captif_perdu`) quand `echec_si_mort` est posé
  (`ResolveurTour::echouerSiCaptifCacheTombe()`, après chaque action d'un héros).

### L'insubstantialité — `regles.insubstantialite`, option `insubstantiel`, réaction (lot E2, 2026-11-27)

*Spirit Queen's Torment* q. 14 : « Each hero may become insubstantial three times. Each use can be used to ignore any one
source of damage, to pass through walls or solid objects on a hero's next move (they die if they end in a solid square), or
to roll 2 additional movement dice. » `Classique\Insubstantialite` :
- `regles.insubstantialite {usages}` (≥ 1) : un compteur par héros pour la quête (`quetes.drapeaux._insubstantiel`).
- IGNORER UN DÉGÂT — une RÉACTION (René, 2026-11-27) : `MoteurReactions::proposer()` dépose, pour tout coup quelle qu'en soit
  la source et avant les autres réactions, `{action: annule_degats, insubstantiel: true, nom: "Insubstantialité",
  description: "Devenir insubstantiel et ignorer ces dégâts (N usage(s) restant(s))."}` (`reaction_proposee` sur le canal du
  pilote). Acceptée : le coup est défait (annonce `reaction` ordinaire) et un usage part.
- Option **`insubstantiel`** (créneau `interaction`), `id: insubstantiel_murs` / `insubstantiel_des`, `parametres.usage` :
  offerte avant le premier pas du tour (`deplacement_restant` nul, pas `a_deplace`), une fois chacune par tour, tant qu'il reste
  des usages ; `des` seulement une fois le jet du tour fait. `murs` : le héros traverse la roche à CE déplacement
  (`MoteurSorts::traverseRoche()`, comme le sort) ; `des` : deux dés rouges ajoutés au jet du tour (`deplacement_tour`,
  `detail_deplacement_tour.des`). Le résolveur relit `usagesDuTour()` (422 sinon). Annonce `insubstantiel {nom, usage, des?,
  deplacement?, restants}` : « Albrecht devient insubstantiel : deux dés de plus (3 + 5), 15 cases ce tour — 2 usage(s)
  restant(s) ».
- Écart écrit : « they die if they end in a solid square » ne se joue pas — les destinations publiées n'offrent jamais la roche.

### Le barde de remplacement — `campagne.barde_de_remplacement` (lot E2, 2026-11-27)

*Spirit Queen's Torment* p. 4 : « If no one is playing the bard hero and a hero dies, place the bard hero in the room with the
dead hero. The player of the dead hero now controls the bard hero and can immediately pick up any items held by the fallen
hero. The bard hero may not take actions on the turn they appear. The appearance of the bard hero in this way may only
happen once during this quest series. » ; q. 3 : « Once Sigill has been found ». `Classique\BardeDeRemplacement` :
- `campagne.barde_de_remplacement {si_drapeau?}` (clé de la CAMPAGNE).
- À la mort d'un héros (`MortHeroic::mourir()` : modes heroic et standard), si la règle est posée, le drapeau atteint, le
  remplacement jamais fait (`groupes.drapeaux_campagne._barde_remplacant`) et qu'aucun héros du groupe n'est barde (le mort
  compris) : un barde NEUF naît au joueur du mort (`CreationHeros`, niveau 1, carte et équipement de départ — René,
  2026-11-27), entre au groupe et à la quête (`participants`), paraît à la case du mort (ou la plus proche, libre), a déjà joué
  ce tour, et ramasse AU SAC tout ce que portait le mort (l'annonce `heros_mort` porte alors `affaires: "au_barde"`).
- Annonce `barde_remplacant {mort, personnage_id, nom, x, y, objets}` : « Un barde paraît auprès de Grom : le joueur le prend
  en main et ramasse ses affaires — il agira au prochain tour ».
- `CreationHeros::creer()` est désormais le seul endroit qui fait naître un héros (roster et barde).

### Les jetons Spawnling — errant qui s'accroche, effet `rejetons` (lot E2, 2026-11-27)

*Jungles of Delthrak* (F9907) : « Wandering Monster in the Quest: Spawnling. When the Wandering Monster card is drawn, place a
Spawnling tile on the triggering hero's card. The hero's turn immediately ends. » ; les cocons (q. 3 C, 6 C, 11 D, 13 D) :
« one Blightcrawler Spawnling. Place a Spawnling tile on the hero's card. That hero's turn immediately ends ».
`Classique\Rejetons`, le jeton du mode RPG (`jetons_rejeton` : 1 PV indéfendable par jeton à chaque fin de tour, action
`detacher_rejetons`) :
- **L'errant** : quand le `monstre_errant` de l'auteur porte `s_accroche` (le `rejeton-putride`), la carte (fouille, piège à
  errant, effet `errants`) ne pose aucune figure : `nombre` jetons (1 par défaut) sur la fiche du héros, et son tour s'arrête.
  Résultat de la fouille : `{issue: "errant", rejetons: {nombre, jetons, personnage_id, nom}}`. Fil : « Un rejeton
  s'accroche à Albrecht : son tour s'arrête (1 jeton(s) sur sa fiche, 1 PV chacun à chaque fin de tour) ».
- **L'effet de note `rejetons {nombre?}`** (1 à 6, 1 par défaut) : la même pose sur le héros qui déclenche. Résultat de
  l'effet `{nombre, jetons, personnage_id, nom}`, même ligne au fil.
- « The hero's turn immediately ends » : `Classique\FinDeTourForcee`, un marqueur de `capacites_tour` (`fin_de_tour_forcee`)
  que la résolution lit avec les autres fins de tour forcées — le créneau devient `tour`, toute la fin de tour se joue (les
  jetons rongent déjà).
- La fin de tour relit le compte de jetons EN BASE (une note les pose pendant la résolution, par sa propre copie de l'état).

### Les cocons — `meuble_detruit` par salle, effet `en_ordre`, apparition `pres_du_heros` (lot E2, 2026-11-27)

*Jungles of Delthrak* q. 3 C : « For each cocoon a hero destroys, they find the following (one at a time and in order): one
Potion of Healing, one gem worth 200 gold coins, and one Blightcrawler Spawnling » ; q. 6 C : « If a hero destroys one of the
cocoons, place a Blightcrawler next to that hero. It immediately attacks. »
- Déclencheur **`meuble_detruit`** : cible `{mobilier}` (ce meuble) ou, désormais, `{salle}` (n'importe quel meuble de la
  salle). Le héros qui l'a détruit (par l'action du cocon, une attaque, un jet de Body) est celui de la note :
  `MoteurMobilier::detruire()` et `infligerDegats()` prennent un `?Personnage $par`.
- Effet composé **`en_ordre {etapes: [{alors: [effets]}…]}`** (au moins une étape ; jamais imbriqué dans un autre composé) :
  chaque fois qu'il se joue, l'étape suivante ; toutes jouées, plus rien. Compteur en base (`quetes.drapeaux._en_ordre`,
  sous le repère de la note et l'empreinte de ses étapes). La note est `une_fois: false`. Résultat `{etape, total,
  effets}` (`etape: null` une fois épuisé — fil : « Il n'y a plus rien à trouver »).
- Effet **`apparition`**, booléen facultatif **`pres_du_heros`** : chaque figure paraît au plus près du héros qui déclenche
  (la case `x, y` de la pose sert sans héros), et frappe aussitôt si elle le touche (`ResolveurTour::frappeDuSurgissement()`,
  annoncée comme `attaque_monstre`).

### Le pont de corde — `regles.pont_de_corde` (lot E2, 2026-11-27)

*Jungles of Delthrak* q. 15 C : « If a hero moves onto a square of the rope bridge during their turn, they must roll one red
die. They make this roll once per turn. […] 1-2: The hero loses their footing and slips! Their turn immediately ends as they
cling for dear life. They cannot take any actions or defend against attacks until the start of their next turn. 3-6: The
hero steps nimbly and may continue their movement. Monsters and heroes under the effects of a Spiderstep Potion are not
affected by the rope bridge. » `Classique\PontDeCorde` :
- `regles.pont_de_corde: [{x, y, l, h}]` (au moins un rectangle, dans le plateau).
- La marche du héros (`resoudreDeplacement()`, avec la glace qui tronque le trajet) : la PREMIÈRE case de pont du trajet
  lance le dé, une fois par tour (marqueur `capacites_tour`), jamais sous le buff de l'Élixir de pas d'araignée ; le jet ne
  compte que si le héros atteint la case (un piège peut l'arrêter avant). Sur 1-2, le trajet s'arrête sur cette case, son
  tour s'arrête (`FinDeTourForcee`) et il ne se défend plus (`MoteurSorts::defenseNulle()`, 0 dé) jusqu'au début de son
  prochain tour (le marqueur meurt avec `capacites_tour`, à l'ouverture du round). Les monstres ne sont jamais concernés.
- Annonce `pont_de_corde {personnage_id, nom, de, glisse, x, y}` : « Albrecht perd pied sur le pont de corde (dé : 2) et s'y
  agrippe : tour terminé, sans défense jusqu'à son prochain tour » / « … passe le pont de corde d'un pas sûr (dé : 5) ».

### Le cristal — `amplifie_canaliser_effroi`, `regles.relevements` (lot E2, 2026-11-27)

*Jungles of Delthrak* p. 3 : « If a monster casts Channel Dread while adjacent to the crystal cluster, they add 1 to their roll
result » ; q. 4 E : « If a Goblin is defeated in this room and the crystal hasn't been destroyed, the Goblin transforms into a
Skullblight. »
- Clé de mobilier **`amplifie_canaliser_effroi`** (vocabulaire `MotsClesMobilier`, l'Amas de cristal : 1, migration du
  2026-11-27) : un monstre qui lance *Canaliser l'Effroi* au contact d'un amas DEBOUT (son emprise entière) ajoute la valeur
  à son dé (`MoteurDread::bonusCristauxAdjacents()`), en quête construite seulement — le mode RPG ne change pas. Le détail
  du jet porte `cristal` ; le fil l'affiche en modificateur « amas de cristal ».
- **`regles.relevements: [{salle, de, en, sauf_drapeau?}]`** (`Classique\Relevements`) : une figure du type `de` vaincue dans
  la salle se relève aussitôt sur sa case en une figure du type `en` (active, révélée), avant le constat de salle vidée ;
  `sauf_drapeau` arrête la règle (le cristal détruit : une note `meuble_detruit` qui pose le drapeau). Annonce `relevement {de,
  en, instance_id, x, y}` : « Gobelin se relève aussitôt : Crâne putride se dresse à sa place ».

### La faille planaire — apparition `au_hasard`, effet `vaincre_tous` (lot E2, 2026-11-27)

*Jungles of Delthrak* q. 14 : « At the end of Zargon's turn, the planar rift creates one monster. Place that monster on any
unoccupied square within 5 squares of the planar rift. Zargon, you may place one of the following monsters (if available):
Raptor, Skullblight, Zombie, or Skeleton. This effect continues until the planar rift is destroyed. When that occurs, all
monsters on the board are instantly defeated and removed from the board. A hero with the Emberwrought Diadem and Sapphire
Skull may take an action while adjacent to the planar rift to hurl the artifacts into the rift. »
- Effet **`apparition`**, booléen facultatif **`au_hasard`** : UNE seule des poses, tirée au hasard (René, 2026-11-27 : aucun
  compte de figurines n'existe en base). Avec une note `tour_du_mj` (`une_fois: false`, `sauf_drapeau`), une figure par tour
  du MJ, posée au plus près de la case donnée (la faille).
- Effet **`vaincre_tous`** : toutes les figures actives du plateau passent `vaincu`, retirées (`habillage.retire`), sans la mort
  de `MoteurDegats` (ni note `mort`, ni prime, ni relèvement) ; une fin `vaincre` les compte. Résultat `{vaincus: [noms]}`.
- Les artefacts se jettent par le réceptacle (`regles.receptacle_objets`, déclencheur `objet_jete`) ; deux objets attendus
  s'enchaînent par drapeaux (`si_drapeau` / `sauf_drapeau`). Écart écrit : le sacrifice (« a hero holding both artifacts could
  move into the planar rift ») ne se joue pas — la faille est faite d'abîme, on n'y entre pas.

### Le Tacticien en mode classique (lot E2, 2026-11-27)

*Jungles of Delthrak* p. 48 : « Clever Tactician — These monsters may move before and after taking an action. They roll 1
additional Attack die when targeting a hero adjacent or diagonal to another monster. »
- En quête construite, le dé de flanc (`bonus_flanc` de l'attaque de monstre) ne va qu'à un monstre `tacticien`, et le flanc
  compte la diagonale (`MoteurDread::cibleFlanquee()`, `Grille::sontAdjacentes(…, $diagonales)` : le texte la nomme).
- Du 2026-08-10 au 2026-11-27, l'attaque de monstre principale (`ResolveurTour::resoudreAttaqueMonstre()`) donnait ce dé à
  TOUT monstre dont la cible était flanquée, tacticien ou non. Corrigé dans les deux modes (René, 2026-11-27) : le tacticien
  seul ; le mode RPG garde le flanc orthogonal.
- Le second mouvement (« move before and after ») reste le repli d'après l'attaque (`replierTacticien()`), déjà joué.

### Les compagnons animaux offerts — `campagne.compagnons_animaux` (lot E2, 2026-11-27)

*Jungles of Delthrak* p. 9 (et *Against the Ogre Horde* p. 8-9) : « Animal allies are faithful companions who can be recruited
at no cost to accompany a hero on a quest, so long as there are fewer than four hero players. The animal ally must be
recruited before the quest begins. […] A hero can control only one animal ally at a time. » Décision de René (2026-11-27) :
comme le livret — avant chaque quête, un animal gratuit par héros, pour cette quête. `Classique\MercenairesCampagne` :
- `campagne.compagnons_animaux: {offerts: [slug…]}` (clé de la CAMPAGNE ; des animaux recrutables du catalogue des
  mercenaires — `catalogue_inconnu` sinon). Le catalogue du constructeur publie `compagnons`.
- Au hub, tant que le groupe compte moins de quatre héros actifs : chaque animal offert est recrutable à **0** po
  (`groupe.recrutement.offres[].decisions[].compagnon_offert: true`, `prix: 0`), un par héros (« emmène déjà un compagnon
  animal »), jamais contre un jeton. Le recrutement est ouvert (`recrutement_ouvert`) même sans clé `mercenaires` ;
  `recrutement.classique.texte` le dit.
- L'animal est un `groupe_mercenaires` `offert`, payé pour la prochaine quête (`paye_jusqu_au_rang`), posé au départ comme tout
  allié. Il repart à la fin d'une quête gagnée (`FinDeQueteConstruite`) et, en filet, au départ d'une quête de rang plus
  élevé (une quête perdue garde le sien pour la rejouer). L'offre du compagnon du mode RPG (`CompagnonOffert`) reste fermée
  au classique.

### La Crypte — `jet_defense`, `pieges[].le_plus_proche`, `regles.glissades` (lot E2, 2026-11-27)

*The Crypt of Perpetual Darkness* (G1798) :
- q. 7 B : « The hero must roll their Defend dice against 3 points of damage from the glowing ooze. » Effet **`degats`**, booléen
  facultatif **`jet_defense`** : chaque héros touché lance ses dés de défense (`MoteurSorts::desDefenseHeros()`), chaque
  bouclier blanc pare un point. Résultat `{degats, nom, body, defense: [faces], pares}` (par cible sous `cibles[]` avec
  `toute_la_salle` / `tous_les_heros`). Fil : « Albrecht se défend contre 3 point(s) : 1 paré(s), perd 2 point(s) de Corps ».
- q. 3 A : « any hero who searches for traps finds only one trap—the one closest to them ». **`pieges[].le_plus_proche: true`** :
  parmi les pièges cachés ainsi marqués de la zone fouillée, la fouille ne révèle que le plus proche du fouilleur
  (`MoteurPieges::revelerAutour()`) ; les autres pièges de la zone se révèlent comme toujours. (`regles.fouille_piege_un_par_un`,
  lot K5o, vaut pour toute la quête et attend que le piège trouvé soit désamorcé ou déclenché.)
- q. 10 A : « Any hero who moves onto it slides all the way down onto the space marked "X" and their movement is done (but they
  may still take an action). If […] the path to the "X" space is not clear, stop at the nearest available space and roll 2
  combat dice to see if any damage is taken by the hero or monster who is landed on. » **`regles.glissades: [{x, y, vers: {x,
  y}}]`** (`Classique\Glissades`) : une case invisible ; le trajet s'arrête dessus, et s'il l'atteint (après les pièges), le
  héros glisse sur `vers`, ou, prise, sur la case libre la plus proche — la figure qui occupe `vers` encaisse 2 dés de combat,
  un crâne = 1 point, sans défense (décision écrite). Déplacement fini (`deplacement_restant: 0`), action restante ; la salle
  d'arrivée se révèle. Annonce `glissade {personnage_id, nom, de, vers, arrivee?, bloque?, faces?, percute?: {nom, degats}}`.

### Morcar — profil `increvable`, `regles.salle_tenebreuse` (lot E2, 2026-11-28)

*Wizards of Morcar* (G1504) :
- q. 2 D : « Ragnar cannot be killed in this quest (he always has at least one Body Point left) » ; q. 7 B : « Any wound that
  would reduce him to less than 1 Body Point is ignored. He may be killed once his heart is destroyed. » Clé de profil d'une
  figure **`increvable: true | {sauf_drapeau}`** (`InstanceMonstre::estIncrevable()`) : un coup qui l'achèverait la laisse à
  1 PV (`survie_increvable`, journal `reaction_monstre {mecanique: "increvable"}` — « … reste debout à 1 PV ») tant que le
  drapeau n'est pas posé (le cœur : un geste de quête, ou une note, qui pose le drapeau).
- q. 4 B : « Any figures in the room other than skeletons, zombies, or mummies will attack and defend with 2 fewer dice than
  normal. No ranged attacks may be used. » **`regles.salle_tenebreuse: {salle, epargnes?: [slugs]}`**
  (`Classique\SalleTenebreuse`) : −2 dés, jamais moins d'un, en attaque et en défense, pour toute figure de la salle sauf les
  types épargnés (héros : `frapper()`, `desDefenseHerosDetail()` ; monstres : `attaqueEffective()`, `defenseEffective()`) ;
  aucune figure de la salle ne tire (`MoteurSorts::tirInterdit()`, `attaqueDistanceEffective()` → `null`). Un héros qui voit
  dans le noir (`vision_nocturne`) n'en souffre pas (décision écrite). Distincte de `regles.obscurite_magique` (*Crypt*).
- q. 3 D : « If a hero touches/strikes the wall […] it flutters and dissipates. It is an illusion. The illusion wall can't be
  found by searching but can be walked through. » **`blocs[].illusoire: true`** (`Classique\MursIllusoires`) : de la roche
  (marche et vue bloquées, aucune fouille ne le trouve) jusqu'à ce qu'un héros à son contact le touche — option gratuite
  `toucher_mur_{x}_{y}` (type `toucher_mur_illusoire`, créneau `interaction`) ; la case redevient du sol. Résultat
  `mur_illusoire {personnage_id, nom, x, y}` : « Albrecht tend la main vers le mur : il ondoie et se dissipe — ce n'était
  qu'une illusion ».
- p. 4 : « Contents of chests are not found until the first time a hero adjacent to that chest searches the room. Heroes who
  are not adjacent to the chest draw from the treasure deck instead. » Clé de CAMPAGNE **`coffres_renforces: true`**
  (`Classique\CoffresRenforces`) : dans une salle qui contient un « Coffre », la note `fouille_tresor` ne joue que pour un
  héros au contact d'un coffre de la salle ; les autres tirent une carte du paquet (la note n'est pas marquée jouée). Une
  salle sans coffre n'est pas concernée.
- q. 7 : « A hero that moves into a tunnel on their turn rolls two red dice and chooses one, then places their figure on or
  adjacent to a tunnel with the matching number. If they roll a number that matches the entrance they are on, they move to
  room E. » **`regles.labyrinthe: {tunnels: [{numero 1-6, x, y}], sortie: {x, y}}`** (`Classique\Labyrinthe`) : le trajet
  s'arrête sur un tunnel ; deux dés rouges, gardés en base (`quetes.drapeaux._labyrinthe`), déplacement fini. Tant que le
  dé n'est pas choisi, le menu est FORCÉ : `sortir_labyrinthe_{de}` (gratuit), un par valeur, libellé « Garder le 3 — vers le
  tunnel 3 ». Il ressort au plus près du tunnel de ce numéro, de la sortie s'il a tiré son entrée, de son entrée si aucun
  tunnel ne porte ce numéro ; la salle se révèle. Annonces `labyrinthe_jet {nom, depuis, des}` et `labyrinthe_sortie {nom, de,
  vers, x, y}`. `carte.tunnels: [{numero, x, y}]` (hors du brouillard) : la table dessine le numéro. Les MONSTRES (« may
  emerge into any discovered area without rolling ») : au tour du MJ, un monstre qui n'atteindrait aucun héros par le chemin
  normal mais peut gagner un tunnel s'y engouffre et ressort, sans dé, au contact du héros le plus proche qui se tient dans une
  zone découverte (`Labyrinthe::voyageDuMonstre()`), puis attaque comme d'ordinaire. Annonce `labyrinthe_monstre {monstre,
  instance_id, depuis, x, y}` : « Orque s'engouffre dans le tunnel 1 et surgit du labyrinthe ! ».
- p. 4, *Ambush* : « Dreadshifters in this expansion pack appear to be either a chest or a door. » **`monstres[].deguise:
  "coffre" | {porte: n|s|e|o}`** — un monstre posé qui a `embuscade` (`valeur_invalide` sinon, et sur une apparition). Le
  coffre : un faux meuble sur sa case (`MoteurEmbuscade::deguiser()`) ; la porte : une porte FERMÉE publiée sur ce bord de sa
  case dans `carte.portes`, exactement comme une vraie (`EmbuscadesClassiques::faussesPortes()`), hors de la grille des
  portes. Les quatre déclencheurs du livret (`Classique\EmbuscadesClassiques`) : un héros dans les 8 cases autour (la marche,
  comme au RPG) ; une fouille (pièges et portes) dans sa salle ou son couloir ; une fouille du trésor de sa salle — le meuble
  disparaît, la figure paraît au contact du fouilleur et frappe aussitôt ; le tour du MJ — toute embuscade sur le plateau
  (salle découverte, case de couloir vue). Annonce `embuscade {monstre, instance_id, declencheur, etait: coffre|porte, cause?:
  fouille|tresor|tour_du_mj, position}`.
- p. 8 : « Once a hero has become a Warden (after completing Quest 2) […] Wardens may each hire up to four followers at any time
  between quests. […] as long as they are paid 10 gold coins at the end of each quest. If they are not paid for their
  services, they will leave. Wardens must then pay their full Price to Hire. » Régime de mercenaires **`gardien`**
  (`mercenaires {regime: "gardien", offerts}`) : recrutement au hub seulement une fois Gardien (`Groupe::estGardien()`, deux
  quêtes achevées), au prix plein de la bourse du recruteur, quatre par héros (`MercenairesCampagne::MAX_PAR_GARDIEN`) ; au
  départ de chaque nouvelle quête, 10 po par mercenaire (`ENTRETIEN_GARDIEN`) de la bourse de son recruteur, sinon il part
  (`mercenaire_retenu` / `mercenaire_congedie`).
- p. 11-12 : Hopekins Rest. Clé de CAMPAGNE **`faveurs_hopekins: true`** : `FaveursHopekins::campagneAvecMorcar()` répond oui
  pour ce groupe classique (au RPG, le bestiaire) ; tout le reste est le moteur des faveurs du RPG, tel quel — le tour de
  visite au hub une fois Gardien (`visite_hopekins` publié par `/moi`, `ChoixLieuHopekins`), « Prêt ! » refusé tant que le
  héros n'a pas choisi, les neuf faveurs et leurs lecteurs.
- q. 1 : « Mercenaries are neutral and will not move or attack unless they are attacked first. » Profil **`neutre: true`**
  (jamais avec `inactif`) : la figure dort (`MoteurDormants::DECLENCHEUR_NEUTRE`), mais on peut l'attaquer ; attaquée,
  elle s'éveille, elle seule (`attaqueSubie()`) ; l'effet `eveiller` la retourne aussi (« All Mercenaries are now treated as
  monsters »).
- q. 2 A : « You may pray as an action. […] When these Golems defend, one black shield rolled blocks all hits. When the last
  Golem is defeated, the hero who prayed Unearths an Artifact. » La prière est un geste de quête à choix (`gestes`) ; capacité
  de profil **`bouclier_noir_pare_tout`** (`frapper()`, sur le jet retenu : un bouclier noir et le coup ne blesse pas,
  `meta.bouclier_noir_pare_tout`) ; effets `objet` / `objet_au_hasard`, paramètre facultatif **`au_heros_du_geste: index`** —
  au premier héros qui a fait ce geste (`quetes.drapeaux._gestes`), sinon au héros de la note.
- q. 7 D, q. 10 D : « with Hammer of Ruin and Scrolls of Morcar already cast on her ». Profil d'une figure posée **`sorts_actifs:
  [slugs]`** — des améliorations de Dread (`type: amelioration`, `valeur_invalide` sinon ; publiées dans
  `vocabulaires.sorts_d_amelioration`) : leur état est posé au départ de la quête par `MoteurDread::poserAmelioration()`
  (jetons d'ombre, +2 dés d'attaque), le même point que le sort lancé en jeu.
- q. 9 : « Wandering Monsters in the Quest: Take a turn with one of the Sorcerers (only if available) ». **`monstre_errant:
  {tour_de: [index]}`** : la carte (fouille, piège à errant, effet `errants`) fait jouer tout de suite son tour à la figure
  désignée encore debout et sur le plateau la plus proche du fouilleur ; aucune, rien (`errant_indisponible`). Résultat
  `tour_errant {monstre, instance_id}` ; ses gestes s'annoncent comme ceux d'un monstre.
- q. 3 A : « The first hero to search for treasure may take two treasure cards and choose one to keep. » Effet **`cartes_au_choix
  {nombre?}`** (2 par défaut, 3 au plus — `Classique\CartesAuChoix`) : les cartes sont tirées du paquet de la quête et gardées
  en base (`quetes.drapeaux._cartes_au_choix`) ; le menu du héros est FORCÉ — `garder_carte_{k}` (gratuit), libellé « Garder :
  120 pièces d'or » — et la carte gardée se joue comme une carte de fouille (`appliquerButin()`, résultat `fouille_tresor`) ;
  les autres retournent sous le paquet. Fil de la note : « Albrecht tire 2 cartes : 50 pièces d'or ou 120 pièces d'or — à lui
  d'en garder une ».

### First Light — les portails (lot E2, 2026-11-28)

*First Light* q. 2 (FL-Q p. 13) : « As a hero passes through a portal, they must declare a number between 1-7. Place that hero's
miniature on one of the two squares on either side of the corresponding portal. Using a portal counts as one square of
movement. If both squares are occupied, the hero loses 1 Body Point and is placed on the nearest square of their choice. If a
hero passes through a portal two times on the same turn, they lose 1 Body Point and their turn immediately ends. The first time
a portal is used, set up the room as depicted. Monsters may move through portals to any other portal already used by heroes. »
**`regles.portails: [{porte: index, numero 1-7}]`** (`Classique\Portails`) :
- franchir l'arête d'un portail arrête la marche sur la case d'avant, les cases au-delà rendues au déplacement ; le choix attend
  en base (`quetes.drapeaux._portail`) ; le menu est FORCÉ : `traverser_portail_{n}` (gratuit), libellé « Portail 3 » ;
- le héros paraît sur la première case libre des deux du portail choisi (sinon 1 PV et la case libre la plus proche — choisie
  par le moteur, décision écrite), un pas compté ; un second passage le même tour : 1 PV et fin du tour (`FinDeTourForcee`) ;
  la salle d'arrivée se révèle. Annonce `portail {nom, depuis, numero, x, y, degats, fin_de_tour}` ;
- les MONSTRES : hors de portée par le chemin normal, un monstre qui peut gagner une case d'un portail déjà utilisé
  (`quetes.drapeaux._portails_utilises`) ressort sur une case d'un autre portail utilisé, au plus près des héros
  (`Portails::voyageDuMonstre()`), puis attaque. Annonce `portail_monstre {monstre, depuis, numero, x, y}`.

*First Light* q. 1 (FL-Q p. 11) : « Ambushed Scouts – Skull tiles represent fallen scouts. They do not affect hero movement. A
hero can use an action to search an adjacent scout. They roll one red die. […] The first time a scout is searched, read the
following aloud […]. After a scout has been searched, remove the tile from the board. » **`quete.marqueurs {cases: [{x, y}],
libelle, alors}`** (`Classique\MarqueursFouillables`) : des tuiles sans obstacle (hors salle fermée), publiées sur la carte
hors brouillard (`carte.marqueurs: [{x, y}]`) ; le héros au contact (ou dessus) a l'ACTION `fouiller_marqueur_{x}_{y}`
(type `fouille_marqueur`, `parametres {x, y}`, revalidée au résolveur) ; les effets `alors` se jouent comme ceux d'une note
(repère « marqueur » — un `jet` d'un dé, un `en_ordre` pour « the first time »), puis le marqueur disparaît
(`quetes.drapeaux._marqueurs_fouilles`). Annonce `fouille_marqueur {nom, libelle, x, y, note}`.

*First Light* q. 4 (FL-Q p. 17) :
- « The first hero to search for treasure shuffles the equipment cards and deals four faceup cards. They keep the card worth
  the lowest amount of gold » : effet **`equipement_le_moins_cher {nombre?: 4}`** — le paquet : les 20 cartes Hasbro du
  registre (`config/cartes.php`, `equipement`), tirées sans remise ; à prix égal, la première tirée. Résultat `{nom, cartes,
  garde, don}`.
- « The undead in this room may pass through walls into areas already discovered by the heroes » : capacité de profil
  **`traverse_murs`** — murs et roche franchis (`Grille::autoriserLaRoche()`), figures et meubles non ; l'arrêt seulement en
  zone découverte, la garde des éthérés (`ResolveurTour::estTraversant()`).
- « The secret door cannot be found by searching for secret doors. When the first hero searches for treasure […] Place the
  secret door. The second hero to search for treasure finds […] » : `portes[].cachee` (existant) + `reveler_porte` ; le
  « second hero » : une note `fouille_tresor` à `une_fois: false` portant un `en_ordre` — chaque fouille joue l'étape
  suivante, puis plus rien.

*First Light* q. 5 (FL-Q p. 19) : « shuffle the Dread spells Tempest, Lightning Bolt, and Ball of Flame and deal one for the
creature. The creature knows this spell and may use it once » : **`monstres[].sort_dread_parmi: [slug, …]`** (au moins
deux) — un sort tiré à la pose, gardé dans l'habillage, joint à `sorts_dread`.

*First Light* q. 6 (FL-Q p. 20, 23) :
- « Playing the Battle » (p. 20) : effet **`bataille {heros: [index], zargon: [index]}`** (`Classique\Bataille`) — deux camps de
  figures posées, révélées et éveillées à l'ouverture (leur salle aussi). Décision de René (2026-11-22) : reprendre le Monster vs
  Monster de l'arène « si possible » — son salon et sa manette vivent dans un groupe d'arène ; on en reprend le COUP
  (`ResolveurTour::coupDeBataille()` → `frapperEntreMonstres()`, celui de la Baguette d'Os). Décisions écrites :
  - au tour d'un héros, menu FORCÉ : `bataille_diriger_{id}` (gratuit) — un guerrier de son camp qui n'a pas joué ce round
    (`quetes.tours_mj` date le round) —, puis `bataille_frapper_{id}` (type `bataille_coup`) : le guerrier marche de son
    déplacement vers cet adversaire et frappe s'il l'atteint ; `bataille_frapper_0` le laisse sur place ; le tour s'arrête
    (`FinDeTourForcee`). Le héros lui-même n'agit pas pendant la bataille ; « Terminer le tour » reste offert ;
  - au tour de Zargon : chaque figure de son camp va chercher le guerrier dirigé le plus proche ; les guerriers dirigés ne
    jouent pas pour lui ; les autres monstres du donjon jouent comme d'ordinaire ;
  - un camp sans figure debout : `bataille_finie {vainqueur: heros|zargon}` ; les survivants redeviennent des monstres de
    Zargon (« will attack the heroes as usual »). État : `quetes.drapeaux._bataille`. Annonces `bataille_diriger {nom,
    monstre}`, `bataille_coup {maitre?, monstre, cible, attaque, touches, boucliers, degats, cible_vaincue}`.
  - Écart écrit : le guerrier dirigé ne traverse pas les autres guerriers dirigés (« may move through squares occupied by
    other hero-controlled monsters ») — le chemin de `frapperEntreMonstres()` les contourne.
- D : « The flames inflict 2 Body Points of damage. The hero must roll two movement dice. For each roll result of 6, the
  damage is reduced by 1 point » : `degats.reduit_par_six: n` (1 à 4 dés rouges). « the heroes […] cannot use it until the
  quest is completed » : `objet.inerte_en_quete: true` — la ligne d'inventaire est retenue (`quetes.drapeaux._objets_inertes`),
  `MoteurCharges::utilisable()` la refuse pendant cette quête (menu et usage).
- E : « This secret door cannot be discovered from the corridor » : `portes[].introuvable_du_couloir: true` (porte secrète) —
  la fouille d'un couloir (`ZoneFouille::estCouloir()`) et la vue depuis un couloir ne la trouvent pas.

*First Light* q. 7 (FL-Q p. 25) : « The Ring of Return's listed mechanic may not be used » : **`regles.objets_inertes: [slug]`** —
ces objets ne s'activent pas de toute la quête (`MoteurCharges::utilisable()`, le même garde que `objet.inerte_en_quete`).

*First Light* q. 8 (FL-Q p. 27) :
- « Zargon, at the beginning of your turn: Place one Dread Warrior on the stairway (if revealed) unless one is already placed » :
  une note `tour_du_mj` à `une_fois: false`, et deux options de l'effet `apparition` — **`si_decouverte`** (la case de pose en
  zone découverte : salle découverte, case de couloir vue) et **`une_a_la_fois`** (rien tant que la figure née de cette pose est
  debout ; suivi `quetes.drapeaux._apparitions`).
- D : « Heroes may move from a shaded square in one room to the opposite shaded square in the other. This uses one square of
  their movement roll. There is no line of sight from one room to the next » : **`regles.passages: [{a: {x, y}, b: {x, y},
  si_drapeau?}]`** (`Classique\PassagesDUnPas`) — le héros debout sur un bout, avec un pas de déplacement, a l'option
  `passage_{k}` (type `passage_d_un_pas`, créneau mouvement) : il paraît sur l'autre bout s'il est libre, un pas compté, la
  salle d'arrivée révélée ; le mur reste un mur. Annonce `passage_d_un_pas {nom, de, vers, deplacement_restant}`.

*First Light* q. 9 (FL-Q p. 29) :
- « The first time a hero enters a room via a secret door, they roll one additional Attack die that turn » :
  **`regles.bonus_porte_secrete: true`** (`Classique\EntreeParPorteSecrete`) — franchir l'arête d'une porte secrète vers une
  salle, la première fois de la quête pour ce héros, pose `porte_secrete` dans `capacites_tour` : +1 dé d'attaque dans
  `ResolveurTour::frapper()` jusqu'à la fin du tour. Suivi `quetes.drapeaux._porte_secrete`. Annonce `bonus_porte_secrete {nom}`.
- C : « Hearthkin Horn – Skeletons summoned by the horn roll 2 additional Attack and Defend dice in this room » :
  **`regles.cor_renforce: {salle, attaque, defense}`** (`Classique\CorRenforce`) — un Squelette Hearthkin dans la salle ajoute
  ces dés à son attaque et à sa défense.
- Abraxus (« can attack diagonally ») et la Main de la Sorcière (« may cast two spells on her turn ») : profils existants
  (`attaque_diagonale`, `deux_sorts_par_tour`).

*First Light* q. 10 (FL-Q p. 31) :
- « Each hero may reroll all dice in a roll involving Mind Points once during this quest » : **`regles.relance_esprit: true`**
  (`Classique\RelanceEsprit`). Décision écrite : la relance part d'elle-même au PREMIER jet d'Esprit raté du héros dans la
  quête (un héros relance toujours un échec, et ces jets tombent hors de son tour — même politique « à la première occasion »
  que la malédiction de l'Oracle) ; le second résultat est gardé. Les jets : ceux où le héros résiste avec son Esprit
  (`MoteurDread` : contre-sort, `jet_mind`, oppositions d'Esprit nette, à seuil, et dégâts d'Esprit). Suivi
  `quetes.drapeaux._relance_esprit`. Annonce `relance_esprit {nom}`.
- A : « When an undead monster would be defeated, roll one movement die. Add 1 to the roll result for every other undead monster
  in the room. On a roll result of 6 or more, the defeated monster is unharmed » : **`regles.salle_des_morts: {salle,
  morts_vivants: [slug]}`** (`Classique\SalleDesMorts`, lu par `MoteurDegats` après l'increvable) — l'auteur nomme les
  morts-vivants (« any undead creature (skeleton, zombie, or mummy) », livret de base). Annonce `salle_des_morts {monstre, de,
  bonus, epargne}`.
- Qwindrak (formes tirées au paquet, météore, Dragon et sa flamme) : la fiche du catalogue `Qwindrak the Warlock`, telle quelle.

*First Light* q. 3 (FL-Q p. 15) :
- « Heroes may not end their movement on the eye tile » : **`regles.cases_sans_arret: [{x, y}]`** — jointes, dans
  `FabriqueGrille::pour()`, au jeu des cases interdites à l'arrêt (mare, brasier) : on les traverse, on ne s'y arrête pas.
- « ask them if they want to steal from the chests. If they answer yes, they find 800 gold coins […]. If not, they draw a card
  from the treasure deck » : une offre à deux choix ; le « non » joue **`cartes_au_choix {nombre: 1}`** (désormais permis) — la
  carte se prend au menu forcé (« Garder : … »).
- « A hero in a room marked B may use an action to investigate an adjacent bookcase. They roll one movement die. On a roll
  result of 5+, the hero finds […]. The first time a 1 is rolled, all heroes in that room suffer 1 Body point » : un geste de
  quête, nouvelle clé **`gestes[].pres_du_meuble: index`** (offert seulement au héros au contact de ce meuble debout), un `jet`
  dont l'issue 1 porte un **`en_ordre` à une étape** — `en_ordre` peut désormais se glisser dans une issue de jet ou une offre
  (un seul niveau).
- « The hero receives the Oracle's Blessing / Curse » (FL-Q p. 6) : effet **`oracle {don: benediction|malediction}`** — le
  moteur de l'Oracle du RPG, tel quel (`MoteurOracle` : colonnes du héros, révélation d'une salle ou relance, marque de Zargon,
  levée à 800 po au marché).

### Trois pièges de livret — Sommeil, porte, chausse-trappes cachées (lot E4, 2026-11-28)

Aucune forme de document nouvelle pour les coffres et les poses : `quete.coffres_pieges[]` et `quete.pieges[]` gardent leur
forme, `quete.notes[]` garde la sienne. Trois slugs de plus au catalogue `pieges` (publiés par `GET /constructeur/catalogues`,
réservés au classique : `MoteurPieges::RESERVES_AU_CLASSIQUE`), un effet de note de plus (`jouer_tour`). Tout se lit dans
les vocabulaires fermés : `MotsClesPiege` (les clés d'effet des pièges), `MotsClesQuete::EFFETS` (les effets de note).

- **Piège de Sommeil** (`piege-de-sommeil`, `coffre: true`, `boite: spirit_queen`, `declencheur: ouverture_tresor`,
  `sort_dread: Sommeil`, `sort_cibles: 2`, `desarmable: oui`). Source : *Spirit Queen's Torment* p. 7, quête 4, note D —
  « This chest has a magical trap on it. If a hero searches for treasure in this room before the trap is disarmed, a Sleep
  spell is cast on up to two of the heroes in this room. Both secret doors then open. ». Posé par `coffres_pieges[]` seul
  (`{salle, piege: "piege-de-sommeil"}`, sans `degats`).
  - Déclenchement : la fouille du trésor de la salle, piège non désamorcé — le tour du fouilleur s'arrête, comme pour tout
    piège de coffre (E1). Désarmement et détection : ceux du piège de coffre (`CoffresPieges`).
  - `sort_cibles: 2` = « up to two of the heroes » : **le livret ne dit pas qui les choisit**. Décision de René (2026-11-29) : « endormir les héros les
    plus proches et si égalité d'aller au hasard » — parmi les héros DEBOUT DANS LA SALLE, non tombés et pas déjà endormis, les
    plus PROCHES du coffre (cases à angle droit jusqu'à la case la plus proche de l'emprise du `Coffre` de la salle ; sans coffre
    posé, depuis le fouilleur), une égalité tranchée au HASARD (trois d6 du lanceur injectable par héros).
  - Le sort est le Sommeil du catalogue (`SortDreadSeeder`, type `controle`, condition `Endormi`, rupture au tour) : il
    passe par `MoteurDread::lancerSortDePiege()`, qui accepte désormais un sort de CONTRÔLE (un sort de dégâts reste le seul
    cas de la version précédente). Chaque victime reçoit sa ligne `resultats[]` (`cible`, `effet_applique`, `condition`,
    `rupture_immediate`, `contresort`) dans un seul payload `sort_dread`, porté par `piege_declenche`.
  - **Les portes secrètes ne sont PAS dans le piège** : elles s'ouvrent par la note du livret, `piege_declenche` sur
    `cible: {salle: id}` → `reveler_porte` puis `ouvrir_porte`. Le piège ne sait pas quelles portes sont à lui.
- **Piège de porte** (`piege-de-porte`, `porte: true` au catalogue publié, `boite: spirit_queen`, `declencheur: ouverture_porte`,
  `detectable: true`, `desarmable: oui`, `usage: unique`). Source : *Spirit Queen's Torment* p. 8, quête 5, note B — « Both doors are trapped. If
  either door is opened without disarming the trap, both doors open and the undead take a turn before the heroes! ».
  - **Pose** : `quete.pieges[{slug: "piege-de-porte", x, y}]` avec (x, y) l'UNE des deux cases de part et d'autre de
    `quete.portes[i]`, quel que soit son côté (n, e, s, o : `CarteConstruite::porteMoteur()` les ramène à une arête). Un piège de porte posé
    ailleurs est refusé (`valeur_invalide`, « un piège de porte se pose sur une case d'une porte »). Le livret ne dit pas de
    quel côté : le choix est à l'auteur. La pose est marquée `par_note: true` : aucune case foulée ne le déclenche.
  - **Déclenchement** : un héros qui OUVRE la porte à la main (`ResolveurTour::resoudreOuvrirPorte()`) déclenche chaque piège
    de porte armé (`cache` ou `detecte`) de cette porte — `MoteurPieges::declencherParNote()` → l'arme `declencheur:
    ouverture_porte` (`declencherSurCase()`) : aucun dégât, le piège est dépensé (`declenche`), `piege_declenche` avec
    `contexte: "porte"` est journalisé, et le signal `piege_declenche` part sur la case du piège. La porte forcée (`forcer`)
    ne le déclenche pas : le livret parle d'une porte OUVERTE sans désarmer, et la force est un autre geste (écrit).
  - **Désarmé** (détecté par la fouille, puis désamorcé comme tout piège de sol) : la porte s'ouvre sans rien.
  - **Ce qui se passe** est dans les NOTES de la quête, pas dans le piège : `piege_declenche` sur `cible: {case: {x, y}}` →
    `ouvrir_porte` (l'autre porte) puis `jouer_tour` (les morts-vivants). Le piège ne sait pas quelle est l'autre porte.
- **Chausse-trappes cachées** (`chausse-trappes-cachees`, `chausse_trappes: true`, `detectable: false`, `desarmable: non`,
  `usage: persistant`). Source : *Rise of the Dread Moon* p. 3 (« Caltrops ») — « Do not place a hidden caltrops tile on the
  board unless a hero moves onto the caltrops square and triggers it. A monster never triggers a hidden caltrops tile » ;
  le jet : « the target rolls one combat die. If a white shield is rolled, they may continue their movement… On any other
  roll result, they must end their movement » ; p. 4 : l'Éthéré est insensible à tous les pièges, chausse-trappes comprises.
  - **Pose** : `quete.pieges[{slug: "chausse-trappes-cachees", x, y}]` sur une case quelconque. `CarteConstruite` ne la met PAS
    dans `grille.pieges` : elle entre dans la couche `grille.chausse_trappes` avec **`cachee: true`**. Jamais trouvée
    (`detectable: false`), jamais publiée, jamais retirée : elle reste cachée, et un héros qui marche dessus la déclenche à
    chaque pas (le livret ne la retire pas non plus).
  - **Un seul point de passage** : `ResolveurTour::tronquerSurChausseTrappes()`, le même que pour les chausse-trappes posées
    par un héros (objet « Chausse-trappes »). Une case cachée ne s'arrête QUE les héros (un monstre, `$monstre` non nul, la
    saute). Le pas s'arrête sur un jet qui n'est pas un bouclier blanc, SANS dégât et SANS fin de tour (`fin_de_tour` absent).
  - **Première case** : le trajet d'un héros ne contient pas sa case de départ ; sa case 0 est donc la PREMIÈRE case franchie,
    et elle est testée, un pas d'une seule case compris. Corrigé en classique au lot E4, puis en RPG et en arène sur décision
    de René (2026-11-29) : l'ancienne garde sautait cette case (`ChausseTrappesPremierPasTest`).
  - **Annonce** (une action qui arrête un héros se dit) : `piege_declenche` avec `contexte: "pas"`, `piege.nom`
    (« Chausse-trappes » ou « Chausse-trappes cachées »), `case`, `personnage` ou `monstre`, `faces` (la face du dé de combat),
    `arret` (vrai : le pas s'arrête ; faux : un bouclier blanc laisse passer). Publiée à la MARCHE réelle seulement, jamais à
    un aperçu (`trajetDeLaMarche(..., enMarche: true)`). Aussi pour une chausse-trappe posée par un héros, puisque c'est le
    même point de passage. Seule la classe classique l'annonce : le RPG n'a pas de ligne de plus (branche isolée).
  - **Éthéré** : déjà exempté de toute chausse-trappe à la marche d'un monstre (`trajetDeLaMarche()`) — relevé et testé ici.
- **Effet de note `jouer_tour`** (`{effet: "jouer_tour", monstres: [rangs]}`, paramètre `monstres` = des rangs de
  `quete.monstres`, comme `eveiller`). Source : *Spirit Queen's Torment* p. 8, quête 5, note B : « the undead take a turn
  before the heroes ». Lecteur : `NotesDeQuete::effetJouerTour()` → `ResolveurTour::jouerTourDesFigures()`, qui fait jouer
  `jouerMonstre()` à chaque figure désignée qui est ACTIVE, RÉVÉLÉE, non contrôlée — le patron de l'embuscade
  (`declencherEmbuscade()`), sans la révélation. Les figures ne sont donc jouées que si la note a déjà révélé leur salle
  (`ouvrir_porte` la révèle). Validation : `monstres` non vide, chaque rang posé (`valeur_invalide` sinon). Publié par
  `GET /constructeur/catalogues` (`vocabulaires.effets_de_note`) comme tous les effets de note.
- **Tests** : `tests/Feature/Classique/PiegesLivretE4Test.php` (catalogue, validation, parties jouées : coffre, porte,
  chausse-trappes ; isolement RPG et donjon généré). L'ancien test « écartés E3 » ne pince plus que Bureau, Chaise, Lutrin.

### Glisser un meuble et la salle fusionnée — `glisser_meuble`, `regles.salles_fusionnees` (lot E4, 2026-11-28)

Deux mécaniques du lot « suite » de E3 (la liste de E3 ci-dessous les nomme). Aucune forme de payload ne change, hors une
ligne de fil : un glissement est une annonce `note_de_quete` comme les autres (`effets[].effet: glisser_meuble`). Tout est
réservé au mode classique (une quête construite) : `NotesDeQuete::signaler()` ne joue rien hors d'elle.

**1. Un meuble qui glisse — effet de note `glisser_meuble {mobilier: index, direction: n|e|s|o}`** (`MotsClesQuete::GLISSER_MEUBLE`,
lecteur `NotesDeQuete::effetGlisserMeuble()`, point d'écriture UNIQUE `MoteurMobilier::glisser()`, test de registre
`MotsClesQueteTest`) :
- sources : *Crypt of Perpetual Darkness* G1798 q. 5 D (p. 15 : « slide the desk up in the direction of the arrow one square and
  reveal the secret door behind it »), q. 8 F (p. 21 : « slide the chair down to reveal the secret passage »), q. 9 C (p. 23 :
  « slide the throne one space to reveal the passage behind it ») ; la révélation est `reveler_porte` DANS LA MÊME NOTE, joué
  APRÈS le glissement. Le déclencheur est `fouille_zone` (« fouiller les portes secrètes de la salle ») ;
- DÉCISIONS ÉCRITES : (a) UNE case, toujours (les trois sources disent « one square » ou « one space » ; la chaise ne dit rien
  de plus, et on ne rend pas un nombre que le livret ne donne pas) ; (b) le sens est celui de la FLÈCHE de la carte, lu sur la
  carte imprimée (q. 5 : ouest ; q. 9 : est ; q. 8 : « down », sud) ; (c) la case d'arrivée doit être LIBRE — sol de la même
  salle (ou du même couloir), sans figure, sans autre meuble, sans piège, sans terrain, sans terrain qui interdit l'arrêt, hors
  des escaliers et des portes d'accès (entrée, sortie, passage : le chemin des héros reste libre) —,
  les cases de la pièce elle-même ne comptent pas contre elle ; (d) une case occupée ne force rien : la note NE SE CONSOMME
  PAS, elle reste armée pour la prochaine fouille, et le fil dit « ne bouge pas : sa case d'arrivée n'est pas libre »
  (`raisonGlissade()`, lue AVANT toute consommation) ; et la fouille est tenue pour « répondue » par la note (`attend()`), pour
  que la porte ne se révèle pas en contournant le meuble ; (e) un meuble DÉTRUIT ou retiré ne bloque rien : la glissade n'a
  plus rien à déplacer et la révélation se joue ;
- VALIDATION (`ValidationCampagne::glissade()`) : `mobilier` est un index de `quete.mobilier` (`cible_inconnue`) ; `direction`
  est dans `COTES` (`valeur_invalide`) ; l'emprise déplacée d'une case reste dans la salle du meuble (`mobilier_hors_salle`) et
  dans le plateau (`hors_plateau`) ; `glisser_meuble` n'est admis qu'au PREMIER niveau de `alors` (une note imbriquée dans
  `jet`, `offre` ou `sinon` est refusée : la garde de `glissadeBloquee()` ne la lit pas) ;
- LE MEUBLE POSÉ : la pièce garde sa salle (`salle`, l'index) — une glissade ne change jamais de salle. `FabriqueGrille::pour()`
  relit `carte.grille.mobilier` à chaque requête : la carte de la table et la manette montrent la nouvelle place par
  `EtatGroupe::mobilier()` (même brouillard que la pose) ;
- le fil : `LignesEffetsAutomatiques` rend « Nom glisse d'une case vers le sud » ou « ne bouge pas ».

**Aucun meuble neuf** (vérifié à l'image, 2026-11-28) : le « desk » de la quête 5 (G1798 p. 15, salle D) est l'ÉTABLI
D'ALCHIMISTE (`etabli-dalchimiste`) — même dessin que la légende du livret de base (F2847 p. 33), tourné d'un demi-tour —, et
la « chair » de la quête 8 (p. 21, salle F) est le TRÔNE 1×1 (`trone`), posé à côté d'un établi. Le texte d'une note nomme une
pièce autrement que la légende : c'est la légende qui dit quel meuble poser.

**Ex-écartés, LIVRÉS au lot E4 suite (2026-11-29, section « Les miroirs que franchissent les figures… »)** : *First Light* q. 7
(« move the chair to an unoccupied square in the room », livret de quêtes p. 25) — `deplacer_meuble`, sur la tentative de fouille ;
*Wizards of Morcar* q. 7-8 D (« slide the tomb upwards », p. 33 : le texte dit « QUESTS 7 & 8 », non « q. 10 ») — la tombe glisse
d'une case vers le nord et la sortie est `sortie.cachee_jusqua`. Trouvé en plus, même effet : le livret de base F2847 q. 5 E (« the throne slides sideways, revealing a secret door »,
déclenché par la fouille du trésor qui donne la clé de Melar). Le mécanisme le permet. Le sens se lit sur la carte imprimée
(page 13) : le trône de la salle E est collé à l'icône de passage secret, à l'EST ; il se dégage donc vers l'OUEST — lecture
de la carte, à confirmer par l'orchestrateur avant toute saisie. Le livret de production `le-labyrinthe-de-melar`
(René) garde son trône FIXE : le modifier est une décision de l'orchestrateur, sur feu vert.

**2. La salle fusionnée — `regles.salles_fusionnees: [[a, b], …]`** (`CLES_REGLES`, `ValidationCampagne::sallesFusionnees()`,
`CarteConstruite::produire()`, `Salles::fusionner()`) :
- source : *The Frozen Horror* F5815 q. 10 K (p. 17) : « The Ice Gremlin treasure room tile is placed over the two small rooms to
  make one larger room. » ;
- forme : chaque paire est DEUX salles DISTINCTES du plateau, OUVERTES, qui se TOUCHENT par un bord (`Salles::touchent()`, un coin
  ne suffit pas), et qu'aucune autre paire ne réclame. Une salle spéciale ne fusionne pas. Refus : `salle_inconnue`
  (inconnue ou spéciale), `valeur_invalide` (salle fermée, paire non distincte, salle déjà fusionnée, pas de mur commun),
  `type_invalide` (la liste de paires) ;
- LE PRODUIT : la première salle (`a`) porte le nom et la géométrie ; la seconde est ABSORBÉE — une salle de plusieurs rectangles
  (`parties`, comme la salle en L), `fusionnees: [b]` dans la carte. Entre deux rectangles d'une même salle il n'y a AUCUN mur :
  le mur commun disparaît de `murs`. La révélation, la fouille, la ligne de vue, le brouillard et les menus suivent l'index
  de la salle, donc « même salle » partout ;
- LES NOMS : une règle ou une note qui désigne la seconde (`b`) désigne la même salle : tout lecteur d'un identifiant de salle
  passe par `Salles::designe()` / `Salles::nomsDe()` (notes, `brouillard_vivant`, `crevasse`, `marche_en_quete`, `coffres_pieges`,
  `richesses_des_coffres`, `relevements`, `salle_en_contrebas`, la salle de la consigne de confiscation) ;
- UNE PORTE ENTRE DEUX SALLES FUSIONNÉES est refusée (`porte_sans_bord`) : il n'y a plus de mur. `ValidationCampagne::salleEn()`
  rend la salle qui porte, pour toute la validation ;
- `ZoneFouille` et `DemarreurQuete::caseLibreDansSalle()` lisent les `parties` (`Salles::cases()`), ce qu'ils ne faisaient pas.
- ÉCARTÉ, nommé : *Frozen Horror* q. 10 K, seconde phrase : « If the crystal key was stolen from the heroes by Ice Gremlins, the
  key will be here » — le vol de la clé (F5815 p. 19, « Monster Chart ») est joué par `MoteurDread::voler()` : la clé volée est
  PERDUE pour de bon si le Gremlin s'échappe, et rien ne la pose dans la salle. Le moteur ne sait pas faire réapparaître un
  objet de quête à une case : le retour de la clé est un chantier séparé. ⚠ Risque ouvert : `voler()` ne protège pas un objet de
  quête (`objet_de_quete`) ; une clé peut donc être perdue en mode classique dès qu'un Gremlin a `vol_objet`. À trancher (René).

### Les miroirs, le Charme lunaire, le lunarium, la table du sorcier, le départ dans une salle, la fin « passages » (lot E4, 2026-11-28)

Sources : *Rise of the Dread Moon* (F6646) p. 3 (règles : miroirs, Charme lunaire, table du sorcier), q. 6 D, q. 7 C et G, q. 9 C,
q. 10 ; *Mage of the Mirror* (F7539) p. 4 (« Lunarium Flask »), q. 9 B. Tout est réservé au classique (`Quete::estConstruite()`).

- **Le miroir** — `regles.passages[]`, trois clés facultatives sur le passage d'un pas (E2) :
  - `miroir: true` : les deux bouts se dessinent. Publié `carte.miroirs: [{x, y, sens_unique, exige}]`, hors brouillard ; `exige`
    est le nom de l'objet à porter, ou `null`. Le menu dit « Traverser le miroir (x, y) » ; le journal, « traverse le miroir ».
  - `si_porte: slug` : seul le héros qui PORTE cet objet a l'option (`PorteurObjet::porte()`). Sans `si_porte`, tout héros passe.
  - `sens_unique: true` : on ne passe que de `a` vers `b` (MM q. 9 B : « Heroes cannot return to room B via the mirror »).
  - `si_drapeau` (inchangé) est l'activation (MM q. 9 B, « the mirror turns black ») : une note `entree` sur les cases voisines
    du miroir (`cases`), avec `si_porte: lunarium`, pose le drapeau ; le passage `si_drapeau` sans `si_porte` est alors ouvert à tous.
  - Décisions écrites : un miroir coûte UN pas, comme le passage secret (DM q. 7 G : « That hero can continue to move if they have
    movement left ») ; le lunarium n'est PAS consommé (le livret dit « coat themselves », il ne dit pas qu'il se perd).
  - LIVRÉ au lot E4 suite (2026-11-29, section « Les miroirs que franchissent les figures… ») : les figures qui traversent le
    miroir après un héros (DM q. 7 G), par `Portails::voyageDuMonstre()`. Écarté toujours : Mage of the Mirror q. 9 → 10 (le miroir
    qui mène à une AUTRE quête) — pas de passage inter-quête.
- **Le porteur** — `PorteurObjet::porte($heros, $slug)` (sac ou main) est le point de passage unique :
  - `quand.sauf_porte: slug` (négation de `si_porte`, DM q. 7 C) : la note ne joue que si le héros qui déclenche NE porte PAS
    l'objet. Sans héros qui déclenche, ni `si_porte` ni `sauf_porte` ne tiennent. Le même objet en `si_porte` et `sauf_porte` : refus
    `valeur_invalide` (la note ne jouerait jamais).
  - `gestes[].si_porte: slug` : le geste n'est offert qu'à un héros qui porte l'objet (`GestesDeQuete::disponibles()`).
  - `coffres_pieges[].sauf_porte: slug` (DM q. 7 C : « If a hero opens it without wearing a Lunar Charm, they lose 2 Body Points ») :
    le coffre ne frappe pas qui porte l'objet ; il est alors désamorcé pour tout le monde (`CoffresPieges::declencher()`). Décision :
    la condition vit sur le PIÈGE, et non sur une note de fouille, parce qu'une note de fouille REMPLACE la carte de trésor
    (`NotesDeQuete::attend()`), et le coffre doit rendre son contenu.
  - `coffres_pieges[].introuvable: true` : aucune fouille des pièges ne le trouve (`decouvrir()`) ; `indesarmable: true` : une fois
    trouvé, il ne s'offre jamais au désamorçage (`aDesamorcer()`). DM q. 7 C : « This trap cannot be detected or disarmed ».
- **La chute sans frappe** — effet `tomber {monstres: [index]}` (`NotesDeQuete::effetTomber()`) : les figures posées désignées tombent,
  vaincues (PV 0, retirées), sans héros pour les frapper : ni prime, ni relèvement, ni attaque. Chaque chute est SIGNALÉE (`MORT`) :
  les notes `mort`, `morts` et `salle_videe` la comptent. Ce n'est pas `retirer` (une figure qui fuit ne tombe pas).
  DM q. 6 D (« The mummy will crumble to dust if a hero enters the room with a Lunar Charm ») : une note `entree`, `si_porte:
  charme-lunaire`, effet `tomber`.
- **Le lunarium** — objet `lunarium` (« Lunarium », `ObjetSeeder`) : `tresor`, `unique`, `prix_base` 0 (⚠ non trouvé : aucun prix
  imprimé), `hors_marche`, sans `objet_de_quete`. Sources : DM p. 16 (q. 9 C : « a Lunar Charm can be transformed into lunarium at an
  Alchemist's Bench ») ; MM p. 4 (« Lunarium Flask », la même substance, « the only means of opening a mirror entry »).
  - La transformation : un geste `gestes[]` au contact de l'établi (`pres_du_meuble`), avec `si_porte: charme-lunaire`, et l'effet
    `remplacer_objet {slug: charme-lunaire, par: lunarium, du_heros: true}`.
  - `remplacer_objet.du_heros` (facultatif, booléen) : seul le héros qui déclenche, et UNE pièce de son inventaire (« transform one
    Lunar Charm »). Sans la clé, comportement E2 inchangé : chaque porteur de la quête est changé.
- **La fin « passages »** — `fin: {type: "passages", passage: k, libelle}` (`Quete::OBJECTIF_PASSAGES`) : accomplie quand CHAQUE héros
  DEBOUT a franchi le passage `k` (`quetes.drapeaux._franchissements[k]`) ; au moins un franchissement est exigé, un héros tombé ne
  compte pas. La quête se termine AU franchissement du dernier héros debout (`ResolveurTour::resoudrePassageDUnPas()` →
  `terminerQuete()`), sans marche vers l'escalier (DM q. 9 C : « When all heroes have passed through the Mirror Gates, the quest
  ends »). `passage` désigne un index de `regles.passages` (refus `cible_inconnue`).
- **Le départ dans une salle** — `depart: {type: "salle", x, y}` (`ValidationCampagne::ACCES_SALLE`, `CarteConstruite::acces()`) : une
  case de l'intérieur d'une salle OUVERTE. Les héros se posent dans la salle (la case d'abord, puis les cases libres : `spawnsHeros()`) ;
  ni escalier, ni porte, aucune marche dessinée ; la case est occupée comme une entrée (ni meuble ni monstre). Refus : hors salle
  ouverte (`depart_invalide`) ; une fin `sortir` ou `ramener` sans `sortie` écrite (`valeur_invalide`) ; une `sortie` ne peut pas être
  `salle`. DM q. 10 : « The heroes begin the quest in the room with the Mirror Gates. »
- **La table du sorcier** — `regles.tables_du_sorcier: true` (`Classique\TableDuSorcier`). DM p. 3 : « If a hero is playing as the Elf
  or has a Lunar Charm, they can restore 1 lost Body Point and 1 lost Mind Point if they search a room that contains a sorcerer's table
  for treasure (in addition to any other effects of searching). »
  - Qui : le héros qui fouille le trésor, s'il est elfe (`classe: elfe`) OU s'il porte le Charme lunaire.
  - Combien : 1 point de Corps et 1 point d'Esprit, jamais au-delà du maximum (le calcul de `soigner`).
  - Quand : à chaque fouille du trésor d'une salle qui contient une « Table du sorcier » (meuble de la quête) par un héros qualifié ;
    la fouille elle-même reste une fois par héros et par salle.
  - En plus : le soin vient APRÈS la carte, la note ou le coffre, jamais à leur place (une note de fouille les remplacerait). Annoncé
    comme une note, repère `table_du_sorcier`, déclencheur `fouille_tresor` (`NotesDeQuete::jouerEffets()`).
  - Le meuble reste ce qu'il est pour le RPG (`fouillable: false`, aucun effet) : la règle est un réglage de quête, rien d'autre.
- **Vocabulaire** : `MotsClesQuete::TOMBER` (effet, lecteur `effetTomber`) ; `remplacer_objet.du_heros` (facultatif) ; le déclencheur
  `entree` accepte `cases` (une liste de cases, comme `heros_au_tour_du_mj`). Aucun déclencheur nouveau.
- **Catalogue publié** (`GET /constructeur/catalogues`) : `vocabulaires.types_depart` (nouveau), `vocabulaires.types_fin` (+
  `passages`), `objets` (+ `lunarium`). Aucune autre forme de payload.
- **Payload de jeu** : `GET /etat` publie `carte.miroirs` (hors brouillard, seulement s'il y en a) ; `passage_d_un_pas` porte
  `miroir: bool` ; la note `table_du_sorcier` passe par le fil `note_de_quete`.
- **Isolement** : chaque clé est lue sous `Quete::estConstruite()` ; une quête RPG ou d'arène n'a pas de document construit. Le
  lunarium est `hors_marche` et `unique` : il n'entre dans aucune table de butin. Preuves : `ExtensionsLotE4Test` (en jeu, refus
  nommés), `IsolementLotE4Test`, `ConstructeurCouvreLaValidationTest`.

### Ce que la partie d'essai du lot E4 a corrigé (2026-11-29, mode classique)

Deux agents ont joué `essai-lot-e4` (campagne inventée, `browser-shots/campagne/`) ; chaque défaut ci-dessous a figé ou faussé
la partie :
- **Le Sommeil d'un coffre ne se levait jamais** : la condition était posée avec la source `piege:<nom>`, que le jet de rupture du
  début de tour (`MoteurSorts::conditionsARompre()`) ignore. Source désormais `sort_dread:<sort>`, comme pour un monstre : l'endormi
  lance ses dés d'Esprit à chaque tour, un 6 le réveille (`MoteurDread::controlerHerosDePiege()`).
- **Chausse-trappes** (« they must end their movement », Dread Moon p. 2-3) : un héros arrêté perd le RESTE de ses points de
  mouvement (`deplacement_restant` 0) ; son action reste. Tous les modes (RPG et arène sur décision de René, 2026-11-29).
- **Une sortie à clé reste ouverte** une fois que son porteur l'a franchie (`ResolveurTour`, sortie en personne →
  `VerrouDeSortie::deverrouiller()`) : le porteur qui sortait enfermait ses compagnons.
- **Pas de fouille de MEUBLE en classique** (`fouiller_mobilier_*` ni offert ni accepté, 422) : le livret fouille le trésor de la
  SALLE, et une note dit ce que contient le coffre. La fouille de meuble du RPG y ajoutait de l'or non sourcé et contournait
  `coffres_pieges`.
- **Le journal disait deux fois** chaque coup d'une Stalactite ou d'une Hache : `marche_continue` est posé sur le payload AVANT le
  journal, pour que le déplacement qui porte le même payload le fasse dédoublonner (`JournalCombat::depuisEvenements()`).

### Le coffre d'artefact ne rend pas une carte de trésor (2026-11-29, RPG et arène)

`DeckFouille::choisirArtefact()` écarte toute pièce `effet.hors_marche` (une carte de trésor sans prix : les objets de quête
du mode classique — Cotte de mailles elfique, Tome du sorcier, huile d'immunité… — et les potions des livrets), et son repli
consommable écarte `DeckFouille::CARTES_DE_TRESOR_HORS_COFFRE` (Fiole de soin, Potion d'aconit — « Do not return this card
to the deck »). Sans cela, un coffre RPG sous le thème Mage du Miroir pouvait donner la Cotte elfique à un groupe avec un Elfe
(signalé au lot E3, corrigé sur décision de René).

### Le repaire des voleurs (lot E4, 2026-11-28)

*The Frozen Horror* (F5815) p. 4, tuile « Ice Gremlin Treasure Room » : « Ice Gremlins steal anything they can get their cold
hands on. Their booty is all stored in this room » ; q. 10 K (p. 17) : « If the crystal key was stolen from the heroes by Ice
Gremlins, the key will be here and can be reclaimed by the heroes. » **`regles.repaire_des_voleurs: {salle?: "<id>", objets?:
[{slug, x, y}]}`** (`Classique\RepaireDesVoleurs`), au moins l'une des deux clés. Sans la règle (et en RPG), un objet volé dont le
voleur sort de la vue est perdu. Avec elle :
- **un objet CLÉ** (`objets`, René, 2026-11-29 : « il faut qu'on puisse avoir un repère et un repositionnement spécifique pour des
  objets clés ») réapparaît sur SA case : `quetes.drapeaux._objets_reposes`, publié **`carte.objets_reposes: [{x, y, nom}]`** hors
  brouillard (la table et la manette le dessinent : une clé dorée). Un héros SUR la case ou à son contact a l'ACTION
  **`reprendre_objet_{k}`** (« Reprendre : <nom> », `parametres {k, x, y}`, revalidée par `RepaireDesVoleurs::aPortee()`) ;
  l'objet revient intact (charges, améliorations). Annonce **`objet_repris {nom, objet, x, y}`** ;
- **tout autre objet** est ENTREPOSÉ dans la `salle` (`quetes.drapeaux._repaire_des_voleurs`) ; le héros qui fouille le TRÉSOR de
  cette salle reprend tout le butin, en plus de sa fouille (décision écrite : le fouilleur ; les héros se le donnent ensuite) —
  annoncé comme une note, repère `repaire_des_voleurs`. Sans `salle`, il est perdu ;
- l'annonce `objet_perdu` porte alors `repaire: {case: {x, y}}` ou `repaire: {salle}`, et le fil dit où l'objet est parti ;
- un voleur tué avant de sortir de vue rend l'objet à son propriétaire, comme avant ;
- VALIDATION : un objet (`type_invalide`) qui a `salle` ou `objets` (`valeur_invalide`) ; `salle`, une salle ouverte de la quête
  (`salle_inconnue`), pas une salle `sans_fouille` (`valeur_invalide`) ; `objets`, une liste non vide de `{slug, x, y}` — un slug
  d'objet (`catalogue_inconnu`), une seule fois (`valeur_invalide`), une case du plateau (`hors_plateau`) hors d'une salle fermée
  (`dans_salle_fermee`).

### Le Gardien du réservoir, Vander, la morsure du loup-garou (lot E4, 2026-11-28)

Trois règles des livrets, toutes réservées au classique (`cout: 0`, `Monstre::RESERVES_AU_CLASSIQUE`, `Mercenaire::RESERVES_AU_CLASSIQUE`) :
rien ne change ni pour le RPG ni pour l'arène.

- **Le Gardien du réservoir** (`monstres`, *Jungles of Delthrak* F9907 PDF 17, p. 33, quête 11, note E) : Move 6 · Attack 5 dés ·
  Defend 4 dés · Body 3 · Mind 0 ; jeton « blightweaver » (« Use Blightweaver miniatures to represent them »). Passif
  `attaque_du_groupe` : une attaque contre une figure de sa salle éveille toute la salle (`MoteurDormants::attaqueSubie()`). Le
  réveil à l'ENTRÉE d'un héros est une note `entree` sur la salle qui pose `eveiller` ; `eveiller` éveille désormais toute figure
  DÉSIGNÉE encore endormie, quel que soit son déclencheur (`MoteurDormants::eveillerDesignees()`, Bataille garde son filtre). Les
  gardiens portent `inactif: true` dans le document : la validation de `eveiller` l'exige.
- **La source à boire** (même note E) : `quete.gestes[]` reçoit deux clés. `pres_de_la_mare: true` — au contact d'un terrain `mare`
  posé dans la quête (le terrain qui soigne à la fouille, `MoteurTerrain::mareAuContact()`, adjacence de `Grille::sontAdjacentes()`).
  `apres_geste: <index>` — offert seulement à qui a DÉJÀ fait le geste n° index (`GestesDeQuete::disponibles()`, lu dans
  `quetes.drapeaux._gestes`). Deux effets nouveaux, lus par `NotesDeQuete` : `maximum {cle, body?, mind?}` (le MAXIMUM de Corps ou
  d'Esprit monte, la valeur courante ne bouge pas ; le gain est noté par héros sous `cle` dans `quetes.drapeaux._maxima`) et
  `reprendre_maximum {cle}` (le maximum redescend, jamais sous 1, la valeur courante se borne ; la note est effacée).
  Recette : geste 0 « Boire à la source » (`par_heros`, `pres_de_la_mare`, `si_drapeau` posé par une note `morts` sur les
  gardiens) : `jet {des: 1, issues: [1–4 → soigner {body: "tout"}] [5 → maximum {cle, mind: 1}] [6 → maximum {cle, body: 1}]}` ;
  geste 1 « Boire une seconde fois » (`apres_geste: 0`, `pres_de_la_mare`, même `si_drapeau`) : `reprendre_maximum {cle}` puis
  `degats {body: 3}`. Un geste à chaque tentative, donc sans `par_heros`.
  ⚠ DÉCISION ÉCRITE, faute de texte : un SOIN n'est pas repris par la seconde gorgée (le livret dit « the effects of any previous
  sacred blessing are reversed » sans dire comment défaire des points rendus). Seul le maximum l'est.
- **Vander** (`mercenaires`, *Crypt of Perpetual Darkness* G1798 PDF 5, p. 9, quête 2, note X : « Use the stats shown on the Elf
  card for Vander ») : la carte de l'Elfe est reproduite dans *First Light* (G0978 PDF 6, p. 6-7, lue à l'image) : Attack 2 dés
  (l'épée courte de départ), Defend 2 dés, Body 6, Mind 4, « Movement … 2 Red Dice ». Captif FIGURINE (le mode vient du PROFIL du
  mercenaire, `mercenaires.mode_captif` — ce n'est pas une clé du document ; on pose `captif: {mercenaire: "vander", x, y}`), libéré au contact, il joue juste après son libérateur. Mouvement : capacité
  `deplacement_deux_des_rouges` (`GroupeMercenaire::DEPLACEMENT_DEUX_DES_ROUGES`) — la SOMME de deux dés rouges, tirée une fois par
  round et gardée dans `deplacement_tire` (`GroupeMercenaire::vitesse()`, point de passage de tous les menus d'allié). Les sorts de
  l'Elfe ne sont pas les siens : « use the stats » ne donne que le bloc de combat. Le « allié qui marche à deux dés » du lot est donc la
  carte de l'Elfe (« Movement … 2 Red Dice ») : la phrase n'est pas dans G1798.
- **La morsure du loup-garou** (`monstres`, *Mage of the Mirror* F7539 PDF 6, règle 15 « Turning Heroes into Werewolves », et PDF 14,
  quête 7, errant « Werewolf ») : la figure `Loup-garou` prend les valeurs du loup géant (Move 9 · Attack 6 · Defend 3 · Body 5 ·
  Mind 1, grande figure 1×2 ; jeton « giant-wolf »). Capacité `morsure_loup_garou` (`MotsClesAdversaires::MORSURE_LOUP_GAROU`) : un
  coup qui PORTE (au moins 1 PV retiré, `$subis > 0`) pose la condition DURABLE « Malédiction du loup-garou » (source
  `morsure_loup_garou`), sans jet de résistance — le livret n'en écrit aucun. Un héros déjà maudit ne change pas. La condition entre
  dans `conditions_posees` du coup, annoncée par le fil (« X est Malédiction du loup-garou — … »). Remède déjà au catalogue : Potion
  d'aconit, Potion de restauration supérieure. Lecteur : `ResolveurTour::resoudreAttaqueMonstre()` → `MaledictionLoupGarou::morsure()`,
  qui ne lit que dans une quête construite.

**Validation** (`ValidationCampagne`) : `pres_de_la_mare` exige `true` et une mare posée dans la quête (`terrain`, slug `mare`) ;
`apres_geste` est un index de `quete.gestes`, jamais celui du geste lui-même ; `maximum` exige `cle` et au moins `body` ou `mind`
(entiers ≥ 1) ; `reprendre_maximum` exige `cle`. **Écran** : deux commandes dans l'éditeur de geste (« au contact de la mare »,
« après le geste n° k »), recalées au retrait d'un geste. **Guide** : une section « Le Gardien du réservoir, Vander et le loup-garou ».

### Les objets des livrets, le porteur de deux objets, le contact d'une figure, la durée « fin de la quête » (lot E4, 2026-11-28)

Aucune forme de payload ne change ; `GET /constructeur/catalogues` publie huit slugs de plus (tous `hors_marche`, `rarete: unique`,
`prix_base: 0` — ⚠ non trouvé : aucun prix imprimé). Tout est réservé au mode classique.

- **Objets** (`ObjetSeeder`, bloc « lot E4 ») :
  - `cotte-de-mailles-elfique` (*Mage of the Mirror* F7539 p. 8, récompense de la quête 1 : « This armor gives the Elf two extra
    Defend dice. It may be combined with a helmet and shield. ») : `armure`, emplacement `armure`, `des_defense: 2`, `tag_equipement:
    armure_elfe`, `metallique` (« chain mail », comme la cotte de base), `boite: mage_du_miroir`. DÉCISIONS : elle occupe le CORPS,
    comme la cotte ordinaire — le texte ne nomme que le casque et le bouclier, qui ont leur propre emplacement, et ne se cumule
    avec aucune autre armure de corps. Remise par `recompense.objets` (la quête 1 est solo : l'Elfe est le premier de l'ordre).
  - `tome-du-sorcier` (*Prophecy of Telor* G0052 p. 6, quête 3 note D : « One spellcaster may read it and regain all their spells
    for this quest ») : `consommable`, `restaure_sorts: true` (= TOUS les sorts épuisés, `MotsClesEquipement::RESTAURE_SORTS`, comme le
    Parchemin de Sorts), `cible: heros_adjacent`, `tag_equipement: livre_lanceur`, `objet_de_quete`. Lu une fois : consommé. La garde
    de classe lit le DESTINATAIRE (`MoteurPotions::boire()`), donc un barbare ne le tient pas à la main d'un lanceur.
  - `huile-dimmunite-a-lacide` (*Crypt of Perpetual Darkness* G1798 p. 13, quête 10 A : « an oil of acid immunity which allows one hero
    to avoid the effects of acid damage for an entire quest ») : `consommable`, `immunite_degat: acide`, `duree: fin_de_quete`,
    `condition_appliquee: "Insensible à l'acide"` (`ConditionSeeder`, sans clé `fin`, que rien ne lit), `cible: heros_adjacent`,
    `objet_de_quete`.
  - `moitie-de-cle-donyx-1` et `moitie-de-cle-donyx-2` (*Spirit Queen's Torment* G0053 p. 17, quête 6 note A : « the stone rubble
    reveals half of an onyx key ») : `objet_de_quete`, sans effet propre. Le livret les décrit à l'identique : numérotées ici, sans nom.
  - `lys-netherbloom` (*Jungles of Delthrak* F9907 p. 39, quête 14 voie B), `anneau-du-serment` (*Wizards of Morcar* G1504 p. 19 :
    « Find Ragnar. Show him this. ») et `coeur-de-brak-fellorn` (*Wizards of Morcar* G1504 p. 33, quêtes 7-8 note E) : `objet_de_quete`,
    sans effet propre — c'est leur GESTE qui les fait servir (ci-dessous). `Str::slug()` retire l'apostrophe et déplie « œ ».
  - Tags : l'Elfe reçoit `armure_elfe` (lui seul) et `livre_lanceur` ; magicien, barde, druide et warlock reçoivent `livre_lanceur`.
    Avec l'Elfe, ce sont les cinq classes de `MoteurSorts::LANCEURS`. Un tag que seules ces classes portent ne change rien au RPG.
- **Durée `fin_de_quete`** (`DureeEffet::FIN_DE_QUETE`, neuvième mot-clé ; `docs/regles/vocabulaires-effets.md`). Lecteur :
  `MoteurSorts::absorbeDegat()` — un buff à `fin_de_quete` NE SE DÉTACHE PAS au premier coup absorbé (la Potion de résistance au feu,
  elle, se rompt). Expiration : `FinDeQueteConstruite::regler()` à la victoire, avant la récompense ; et `DemarreurQueteConstruite`, au
  départ de la quête suivante, pour la défaite et la retraite, qui n'ont pas de point de passage classique. Annoncée par
  `MoteurSorts::retirerBuff()`.
- **Porteur de deux objets** : `si_porte` accepte une LISTE de slugs, dans `quand` et dans `quete.gestes[]` : le héros doit porter
  TOUS ces objets. Point de passage : `PorteurObjet::porte()`. Validation : `ValidationCampagne::porteurs()` (liste non vide, chaque
  slug au catalogue). `passages`, `coffres_pieges` et la Table du sorcier restent à un slug. ⚠ L'écran du constructeur ne sait pas
  encore écrire la liste (son menu reste à un objet) : elle s'écrit en JSON, ou par l'outil MCP.
- **Contact d'une figure** : `quete.gestes[].pres_de_la_figure: <rang>` (index dans `quete.monstres`, comme `mort`). Le héros se tient
  au contact (`InstanceMonstre::touche()`, orthogonal, un mur en arête le coupe) d'une figure ACTIVE de ce rang. Validation :
  `indexDe('monstres')` → `cible_inconnue`. Écran : un menu « au contact : … » à côté de « au contact du meuble » ; retirer une figure
  recale les rangs des gestes.
- **Gestes** (`GestesDeQuete`) :
  1. *Le lys* (F9907 q. 14) : `salle` = le mausolée, `si_drapeau: scion_abattu` (posé par une note `mort` du Scion), `si_porte:
     lys-netherbloom`, effet `drapeau`. DÉCISION : le cœur-graine est celui du Scion, déjà tombé — le geste se fait donc dans la salle,
     et non au contact d'une figure. Fin « drapeau » : l'objectif est accompli, et c'est la SORTIE qui clôt la quête (comme toute fin
     drapeau du mode classique, `NotesDeQueteTest`) ; la conclusion du livret se lit à ce moment.
  2. *L'anneau* (G1504 q. 2 D : « Any hero adjacent to Ragnar acquires a special action to show him the Oath ring ») :
     `pres_de_la_figure: <rang de Ragnar>`, `si_porte: anneau-du-serment`, effet `drapeau: ragnar_retraite`. Au TOUR DU MJ suivant, une
     note `tour_du_mj` (`si_drapeau: ragnar_retraite`) RETIRE Ragnar et les mercenaires (`retirer`, jamais une mort : Ragnar est
     `increvable`). ÉCART NOMMÉ : le texte les fait marcher vers la sortie en ouvrant les portes ; le moteur les retire au début du tour
     du MJ, sans simuler la marche ni les portes. L'anneau ne se consomme pas.
  3. *Le cœur* (G1504 q. 7 E : « A hero adjacent to the chest can take an action to destroy the heart ») : `pres_du_meuble: <coffre>`,
     `si_porte: coeur-de-brak-fellorn`, effets `detruire_objet` puis `drapeau: coeur_detruit`. DÉCISION : le texte ne dit pas qui porte
     le cœur ; le fouilleur le prend, et c'est un héros qui le PORTE, au contact du coffre, qui le détruit (le moteur ne connaît que les
     objets portés). La figure porte `increvable: {sauf_drapeau: coeur_detruit}` (lot E2) : un coup mortel la laisse à 1 PV jusque-là.
- **Les moitiés de la clé d'onyx** (G0053 q. 6 A) — FORME CHOISIE, écrite : (1) chaque gargouille vaincue (`mort`) donne sa moitié
  (`objet`) ; (2) une note `entree` sur la case de la porte de sortie, `si_porte: [moitie-de-cle-donyx-1, moitie-de-cle-donyx-2]`,
  joue `remplacer_objet` (`du_heros: true`) : la moitié 1 devient la `cle-donyx` entière (lot E3), puis `detruire_objet` la moitié 2 ;
  (3) la porte de sortie est un verrou `cle` sur `cle-donyx`. Pourquoi : « The two halves fit together and open the locked exit door »
  — les deux moitiés se réunissent dans le sac d'un même héros, qui se tient à la porte ; l'échange entre héros fait le reste.
- **Hors de ce lot, nommé** : le sacrifice d'un Tendril par le Scion (« may sacrifice one of its Tendrils ») n'est pas modélisé ; la marche de
  Ragnar (ci-dessus) non plus ; le point exact où Mentor remet l'Anneau du serment (après l'évasion de la quête 1, selon le texte imprimé)
  se vérifie sur la page avant une campagne réelle. Les images des huit objets sont à générer (orchestrateur).
- **Exceptions de registre, nommées** : `CartesSourcesTest` (`$horsPaquets`) += la cotte, le tome et l'huile (pièces de livret sans carte
  d'armurerie). `MotsClesEquipement::LUES_SUR_UNE_PIECE` += `hors_marche` (lu sur l'objet par `PhaseMarche::estHorsMarche()`).
- **Preuves** : `tests/Feature/Classique/ObjetsLivretE4Test.php` — chaque geste, la récompense, la potion et l'huile passent par le
  menu et le choix (`POST /choix`), les notes par la couture réelle (`NotesDeQuete::signaler()`), et l'isolement (étal, coffre RPG).

### Les miroirs que franchissent les figures, la Frayeur par héros, le meuble porté, la tombe, le prospecteur escorté (lot E4 suite, 2026-11-29)

Cinq lignes de livret restées non jouables au lot E4, tranchées au plus près du texte (le livret fait foi, CLAUDE.md). Aucune
forme de payload existant ne change ; trois annonces s'ajoutent (`miroir_monstre`, `captif_perdu`, et les lignes du fil
`note_de_quete`). Tout est réservé au mode classique (`Quete::estConstruite()`), RPG et arène compris inchangés.

1. **Les Spectres traversent le miroir** — `regles.passages[k].franchissent_monstres: [slug, …]`, sur un passage `miroir: true`
   (refus `valeur_invalide` sans `miroir`, `catalogue_inconnu` pour un slug de `monstres` inconnu, liste vide ou non-liste
   refusée). Source : *Rise of the Dread Moon* F6646 p. 14, quête 7, note G (« If a hero passes through the Mirror Gates, the
   Specters become able to move freely through the Mirror Gates. »). **Décisions écrites** : (a) « une fois qu'un héros a passé »
   se lit sur l'état durable existant, `quetes.drapeaux._franchissements[k]` (`Quete::noterFranchissement()`) : aucun drapeau
   neuf ; (b) « move freely » : une figure de ces espèces ENTRE par un bout du miroir et ressort à l'autre, sur le même modèle
   que les portails (`Portails::voyageDuMonstre()`, le seul point de passage d'un monstre : une figure hors de portée par le
   chemin normal, dont la portée atteint un bout, en sort par l'autre bout, le plus près d'un héros) ; un miroir à `sens_unique`
   ne se traverse que de `a` vers `b`, pour les figures comme pour les héros ; (c) les autres figures ne passent pas. Annonce :
   payload `miroir_monstre` {`monstre`, `instance_id`, `miroir` (l'index du passage), `x`, `y`}, phrase « X traverse le miroir et
   ressort de l'autre côté », journal (`JournalCombat::TYPES`). (d) ⚠ RÉSERVE, à trancher par René : les Spectres sont ÉTHÉRÉS
   (`ResolveurTour::appliquerModeDeMarche()` → `Grille::autoriserEthere()`) : ils traversent déjà les murs dans le chemin normal, et
   atteignent la Réalité sans le miroir. La liste ne leur change donc rien ; elle sert aux espèces qui ne franchissent pas les murs.
   Les éthérés doivent-ils respecter la barrière du miroir ? Le test emploie le GOBELIN (non éthéré), pour que le passage soit la
   seule voie.

2. **La Frayeur à CHAQUE héros** — clé de note `par_heros: true` (facultative, booléen ; refus si `quand.declencheur` n'est pas
   `entree`, la seule forme qui a un héros entrant). Source : *Rise of the Dread Moon* F6646 p. 14, quête 7, note D (« The first
   time each hero without a Lunar Charm enters the room, the statue here casts the Dread spell Fear on them. »). Forme :
   `{repere, quand: {declencheur: entree, cible: {salle}, sauf_porte: charme-lunaire}, par_heros: true, alors: [{effet:
   lancer_sort_sur_heros, sort: frayeur}]}`. **Décisions écrites** : (a) `par_heros` remplace `une_fois` : la note se joue
   UNE fois par héros, et `une_fois` ne la marque jamais dans `quetes.notes_jouees` ; (b) le souvenir est un drapeau réservé
   de la quête, `quetes.drapeaux._notes_par_heros[rang] = [personnage_id, …]` (même forme que `_gestes`) : une colonne JSON
   existante, rien en cache ; (c) « the first time each hero WITHOUT a Lunar Charm enters » : un héros qui entre AVEC le
   Charme ne consomme pas le souvenir, il se fait compter à sa première entrée sans lui ; (d) la statue est le lanceur
   (« La statue »). Lecteur : `NotesDeQuete::signaler()` / `attend()` (`jouee()`, `marquerJouee()`).
   - **Effet `lancer_sort_sur_heros {sort: slug}`** (`MotsClesQuete::LANCER_SORT_SUR_HEROS`, lecteur `effetLancerSortSurHeros()`) :
     le sort est un slug de `sorts_dread` (publié) dont le type est CONTRÔLE à rupture par Mind — Frayeur (Apeuré) ou Sommeil
     (Endormi) ; un autre sort est refusé (`valeur_invalide`). Il passe par `MoteurDread::lancerSortDePiege()` (un paramètre
     `lanceur`, « La statue ») : contresort, garde de la Forge, condition posée, rupture tentée sur-le-champ. Annonce : une
     ligne du fil « Sort de Dread : Frayeur sur X — Apeuré » (ou « résiste », « rompu aussitôt »).

3. **La chaise qui change de case** — effet `deplacer_meuble {mobilier: index, x, y}` (`MotsClesQuete::DEPLACER_MEUBLE`), et le
   déclencheur NEUF `fouille_zone_tentee` (`MotsClesQuete::FOUILLE_ZONE_TENTEE`, salle). Source : *First Light*, livret de quêtes
   FL p. 25, quête 7, note E (« If the heroes search for secret doors, move the chair to an unoccupied square in the room. »).
   **Décisions écrites** : (a) le texte ne demande pas que la fouille TROUVE quoi que ce soit : le déclencheur est la TENTATIVE
   de la fouille de zone (réussie ou non), signalée par `ResolveurTour::resoudreJet()` AVANT la réussite ; `fouille_zone`
   (la réussite, D7) garde son sens ; (b) la case est CHOISIE par l'auteur (`x`, `y` : le coin de l'emprise, après rotation) ;
   (c) une fois (`une_fois` par défaut) : une seule destination par note, donc un seul déplacement ; (d) la chaise n'est pas
   un type de la légende de base (`reference/17_mobilier.md`, 11 types) : la quête pose le **Trône** (même identification que
   la Crypte, quête 8, vérifiée à l'image) — ⚠ à confirmer à l'image avant toute saisie réelle ; (e) les cases d'arrivée
   sont celles du meuble déplacé, dans LA MÊME SALLE (`mobilier_hors_salle`), et libres.
   - VALIDATION (`ValidationCampagne::deplacement()`) : `mobilier` index de `quete.mobilier` (`cible_inconnue`) ; `x`, `y` dans
     le plateau (`hors_plateau`) ; l'emprise dans la salle du meuble (`mobilier_hors_salle`) ; l'emprise NE CHEVAUCHE aucun
     autre meuble, piège, bloc, figure posée ou escalier (`case_partagee`) ; les cases du meuble lui-même se libèrent en partant.
   - AU JEU (`MoteurMobilier::raisonDeplacement()`, la même lecture que `raisonGlissade()` pour l'emprise d'arrivée) : une case
     qui n'est pas libre ne laisse rien bouger — la note reste armée, et le fil dit « ne bouge pas : sa case d'arrivée n'est
     pas libre » (même annonce que la glissade bloquée). POINT D'ÉCRITURE UNIQUE : `MoteurMobilier::deplacer()` ; `glisser()`
     n'écrit plus rien elle-même, elle appelle `deplacer()`.
   - Annonce : « Le trône est porté sur la case (x, y) » (fil `note_de_quete`, effet `deplacer_meuble`).

4. **La tombe qui glisse et révèle la sortie** — aucune clé neuve : `glisser_meuble {mobilier: tombe, direction: n}`, puis
   `drapeau: tombe_glissee`, et `acces.sortie.cachee_jusqua: tombe_glissee`, sur une note `salle_videe` de la salle de la tombe.
   Source : *Wizards of Morcar* G1504 p. 33, quêtes 7 et 8 (page « QUESTS 7 & 8 — DOUBLE QUEST »), note D (« When all monsters
   in this room are defeated, slide the tomb upwards. Read the following to the heroes: « Sir Ragnar appears on the step below
   the tomb… » … This is the hero's exit. »). **Décisions écrites** : (a) le livret ne chiffre pas le glissement : UNE case,
   comme toute glissade (décision (a) de la Crypte, E4) ; (b) la sortie n'existe qu'une fois le drapeau posé
   (`Quete::sortieCachee()` : ni case de sortie, ni option, ni repère) ; (c) la case d'arrivée occupée laisse la tombe sur
   place et la sortie cachée : la note reste armée. (d) le glissement suit donc la même politique que toute glissade, « case
   libre ou non » ne veut pas dire qu'une case occupée est forcée. (e) `sortie.cachee_jusqua` exige une note qui pose ce drapeau :
   une sortie que rien ne fait paraître rendrait la quête injouable (`drapeau_jamais_pose`, lu avec les autres drapeaux de la quête). ⚠ La relecture du 2026-11-22 encodait la sortie comme une
   porte verrouillée (`verrou` + `ouvrir_porte`) : cette quête reste à REENCODER par l'orchestrateur, sur feu vert.
   Le texte de G1504 p. 33 dit « quests 7 & 8 » : la note D est celle de la quête double, non de la quête 10.

5. **Le prospecteur, escorté et sans statistiques** — `quete.captif: {mercenaire: "le-prospecteur", x, y, persiste?: true}`. Le
   mode `escorte` (`Mercenaire::MODE_CAPTIF_ESCORTE`) est désormais accepté par `quete.captif` (refus `valeur_invalide` jusqu'ici) et
   publié par `GET /constructeur/catalogues` (`captifs`, les deux modes). Source : *Mage of the Mirror* F7539 p. 6 (« This tile
   represents the old prospector who acts as an ally and is controlled by the hero who finds him ») ; p. 11, quête 4, note B
   (la herse, « If that hero is killed, the prospector and brass key are returned to their original locations ») ; p. 12, quête 5,
   notes A et D (« If the prospector is with the heroes, hand the lunarium tile to the first hero who searches for treasure »). **Le
   livret ne donne AUCUNE statistique** : pas de carte, une tuile. La forme s'en passe : `mode_captif: escorte` (les colonnes du
   mercenaire ne sont jamais lues pour ce mode) ; il n'est ni une figure, ni un tour, ni une cible. Il est PORTÉ par le héros
   qui le libère (`etat: porte`, `recruteur_personnage_id`), et suit ce héros.
   - **Décisions écrites** : (a) `persiste: true` : le prospecteur reste avec le groupe à la quête suivante (le livret le fait
     passer de la quête 4 à la quête 5) ; un captif escorté vivant, porté en fin de quête, reste `porte` (et `offert`) au lieu de
     devenir un allié `actif` sans case (`Escorte::congedierEnFinDeQuete()`) ; à la quête suivante `Escorte::poser()` ne pose pas
     un second exemplaire : il est déjà avec le groupe ; (b) un porteur qui tombe après un passage SANS case propre (le
     prospecteur a suivi depuis une quête antérieure) le perd : `etat: vaincu`, et le fil le dit ; la pièce D de la quête 5
     (« monsters take the prospector to room D », prison à clé de laiton) n'est PAS modélisée — écart nommé ; (c) à la sortie,
     un captif porté compte comme RAMENÉ si son porteur se tient sur une case de sortie (`Escorte::surLaSortie()` ne lisait que
     `actif` : une quête « ramener » n'aurait jamais pu rendre un escorté). Un porteur SORTI du donjon a emporté le captif :
     il compte comme ramené (son état de héros n'existe plus à la dernière sortie).
   - **Condition** : `quand.si_escorte: slug` (`ValidationCampagne`, slug d'un mercenaire `escorte`, `valeur_invalide` sinon) —
     vraie quand UN héros du groupe PORTE ce captif, où qu'il soit (« with the heroes »). Lecteur :
     `NotesDeQuete::conditionRemplie()` → `Escorte::porte()`. Aucune salle, aucune adjacence : le livret dit « with the heroes ».
   - **La note de la quête 5** : `fouille_tresor` sur la salle A, `si_escorte: le-prospecteur`, `alors: [{effet: objet, slug:
     lunarium}]`. Décision : le prospecteur absent, la note ne joue pas et la fouille tire sa carte de trésor ordinaire ; présent,
     la fiole REMPLACE la carte (règle des notes, LR p. 14). Le lunarium est l'objet existant (`hors_marche`, `unique`).
   - Pour Millandriel (même mode, F7539 p. 16-17, quête 10 note G) : la forme est la même, mais la herse et son jet de force
     ne sont pas modélisés ; NON saisie ici.

- **Vocabulaire** : `MotsClesQuete` — déclencheur `fouille_zone_tentee` (D8), effets `deplacer_meuble` et
  `lancer_sort_sur_heros`. Clés nouvelles, toutes lues par un lecteur testé : `par_heros` (note), `quand.si_escorte`,
  `regles.passages[].franchissent_monstres`, `sortie.cachee_jusqua` (désormais lu par la validation : le drapeau doit être posé
  par une note). Registre testé dans les deux sens (`MotsClesQueteTest`, dont la note complète reçoit les trois nouveautés).
- **Catalogue publié** (`GET /constructeur/catalogues`, `vocabulaires`) : `sorts_de_controle` (Frayeur, Sommeil : contrôle à
  rupture par Mind) et `captifs_escortes` (le Prospecteur, la Princesse Millandriel) ; `captifs` publie désormais les deux
  modes. Payload : `captif_perdu` {`personnage`, `allie`, `allie_id`, `mercenaire_id`} (phrase : « X tombe : Y est emmené… »).
- **Preuves** : `tests/Feature/Classique/LotE4SuiteTest.php` — chaque point, joué par la vraie route (`POST /choix`,
  `se_deplacer`, `fouille`), refus nommés, et l'isolement (une quête RPG ou un donjon généré ne bougent pas).

### Remarques de la partie d'essai, corrigées une à une (lot E4, 2026-11-28)

Chaque point dit ce que le serveur décide et le payload qui le dit (`docs/verdict-lot-e4-2026-11-29.md`, section « Observations sans
correctif »). Mode classique sauf mention ; les remarques 2, 4, 5 et 7 touchent aussi le RPG ou l'arène.

- **1. `quete.sortie` dit la vérité** (`EtatGroupe::sortie()`, `Quete::sortieOuverte()`, `Quete::consigneDeSortie()`).
  - `ouverte` (bool) : l'objectif est accompli (ou le donjon vidé) ET la sortie est là pour le groupe — ni cachée, ni
    verrouillée, et en classique une case de sortie existe. Un verrou PAR HÉROS (`cle`, `condition`) ne se lit pas ici : il est
    dans `verrou`.
  - `type` (`escalier` | `porte` | null) et `lieu` (« l'escalier » | « la porte de sortie » | null) : PAR OÙ l'on quitte le
    donjon. `null` quand la quête n'a aucune case de sortie visible (« passages » sans escalier, sortie cachée).
  - `cachee` (bool) : la sortie n'existe pas encore pour le groupe (`cachee_jusqua`). Tant qu'elle est cachée, rien d'elle n'est
    publié — ni lieu, ni verrou.
  - `verrouillee` (bool) et `verrou` (`{type, libelle}` | null) : POURQUOI elle est fermée. Le libellé est une phrase décidée par
    `Classique\VerrouDeSortie::libelle()` (« scellée : seule une note peut l'ouvrir », « fermée à clé : il faut « X »… »).
  - `consigne` : « Objectif accompli : la porte de sortie est scellée : seule une note peut l'ouvrir. » ; « Objectif accompli : la
    sortie reste à trouver. » ; `null` sans case de sortie (rien par où partir, rien à ordonner).
  - `salle_depart_requise`, `rassemble`, `absents`, `consigne_extraction` : le RPG seulement. En classique, `Quete::sortieEnPersonne()`
    vaut pour TOUTE la classique : « Rejoignez la salle de départ » n'y est plus jamais publié.
  - `carte.escalier` n'est « la sortie » que si `quete.sortie.type == "escalier"` ; sinon c'est l'escalier d'ENTRÉE. La porte de
    sortie est dans `carte.acces` (rôle `sortie` ou `entree_sortie`).
  - Le harnais (`browser-shots/campagne/vue.py`) lit ces champs telle quelle : « ESCALIER d'ENTRÉE » quand la sortie est une
    porte, « SORTIE : … — OUVERTE | VERROUILLÉE | pas encore ouverte », le verrou, la case de sortie.
- **2. La liste des destinations** : aucun écart à état identique. `se_deplacer.parametres.destinations` et le résolveur passent par
  `DeplacementHeros::destinations()` et `figureParmi()` : même grille, même budget. `DestinationsCouloirTest` le prouve case par
  case, avant et après un pas réel. Une case qu'un agent croit « absente » après un pas vient d'une liste lue AVANT ce pas : le
  brouillard des couloirs (`couloirs_vus`, `CouloirsVus::mettreAJour()`) grandit à chaque pas, et la liste se recalcule
  (`GenererMenu::relancerApresResolution()`). Le menu n'est jamais servi périmé : `MenuCourant` le régénère.
- **3. « Quitter le donjon — proposer au groupe »** n'est offert que si l'étape `vote_sortie` est OUVERTE au groupe
  (`Groupe::etapeOuverte(EtapesCampagne::VOTE_SORTIE)`, le même prédicat que `VoteGroupe::lancerSortie()`, qui refuse déjà). En
  classique on quitte EN PERSONNE, par une case de sortie : une quête « passages » sans escalier ni porte n'a donc pas ce vote. Sa
  retraite reste `battre_en_retraite` (vote de retraite ouvert en classique). Le RPG ne change pas.
- **4. Fracasser un meuble** (`detruire_mobilier_{index}`, règle dans `docs/regles/epreuves-et-attributs.md`) : seule une RÉUSSITE
  (`ResultatJet::estReussi()`) fracasse ; un quasi-échec (`reussite_mixte`) est un ÉCHEC et le meuble tient. La réponse publie
  désormais `detruit` (bool) à CHAQUE tentative (`false` quand le meuble tient). `succes` reste le nombre de crânes, comme pour
  tout jet qui porte un `issue`. Le fil : « X — Fracasser : … : réussi | échoué » puis, sur réussite, « Le coffre vole en morceaux :
  le passage est libre ». Le butin d'une pièce fouillable détruite (`butin`, la dernière fouille) se lit comme une fouille
  (`JournalCombat::fouille()`).
- **5. La clé de l'ouverture de round** : `resultat.captifs_repris` devient **`resultat.ouverture_de_tour`** (toutes les annonces
  d'ouverture d'un round sans monstre : captif repris, rupture d'un sort, tour perdu, régénération…). Le fil la lit par
  `JournalCombat::LISTES_PLATES`. **Héros ENDORMI** (`Endormi`) : `GET /menu` ne lui offre qu'une option, `attendre` « Dormir — passer
  le tour » (`MenuMoteur::generer()`) ; le résolveur refuse toute autre option en 422, avant toute dépense
  (`ResolveurTour::resoudre()`) ; sa réponse porte `resultat.type = "heros_endormi"`.
- **6. Une note qui vise une porte DÉJÀ dans l'état voulu** : `ouvrir_porte` et `reveler_porte` publient `deja: true` et la porte
  (`case: {x, y}`, `cote`) quand elle était déjà ouverte ou révélée ; pour la sortie, `porte: "sortie"` et `deja: true` sans case
  (`NotesDeQuete::porteDejaLa()`). Le fil dit « La porte au sud de la case (3, 1) était déjà ouverte ». Le cas réussi ne change pas
  (« Une porte s'ouvre d'elle-même »).
- **7. Errant tiré mais non placé** (`errant_indisponible`) : la RAISON est publiée, `errant_raison` ∈ `figure_absente` (le tour
  d'une figure posée : aucune en jeu), `bestiaire` (la quête n'a plus de figure à lâcher), `pas_de_case` (aucune case libre près du
  fouilleur). La fouille et la note « errants » la disent (`JournalCombat::errantNonPlace()`), au lieu de « un bruit, puis plus
  rien » ou de « aucun monstre errant ne rôde ».
- **8. L'aperçu du constructeur** (`CarteConstruite::apercu()`, outil MCP `apercu`) : le départ se dit `escalier, coin (x, y), 2×2`,
  `porte, intérieur (x, y), côté c` ou `salle, case de départ (x, y)` ; la case de départ d'une salle est marquée `<` ; le verrou
  d'une sortie se dit après sa case ; une sortie cachée se dit « cachée jusqu'au drapeau « nom » » ; les cases de SALLE sont `.`,
  celles de COULOIR `,`, la roche et les blocs `#`. La légende commence par ce lexique.
- **9. La récompense en objet** (`recompense.objets`, `FinDeQueteConstruite`) : sans `chacun`, la pièce va au PREMIER héros de la
  quête, dans l'ordre d'initiative, qui PEUT la porter (`Equipement::estAccessible()`, le même prédicat que l'équipement) ; sans un
  seul, au premier — elle entre au sac, en dépassement au besoin, et ne se perd pas. `chacun: true` : tous, comme avant. L'annonce
  `recompense_quete` porte le destinataire réel.
- **10. Le sort grisé dit POURQUOI** : une entrée `lancer_sort` avec `disponible: false` porte `indisponible: {raison, libelle}`
  (`MoteurSorts::raisonSortIndisponible()`) : `epuise` (déjà lancé ; en classique « un sort par quête », en RPG « redevient lançable
  à la prochaine quête »), `oublie` (`OubliSorts`, cette quête), `deja_lance_ce_tour` (jamais deux fois au même tour). La manette
  affiche le libellé (`ChoixListeSheet`) ; sans `indisponible`, le repli historique reste.

Tests de ces remarques : `SortieDitLaVeriteTest`, `DestinationsCouloirTest`, `RecompenseObjetsTest`, `DestructionMobilierTest`
(détruit, butin), `JournalCombatTest` (errant, deja, ouverture), `PortesVerrouilleesTest` (deja en jeu), `SortsTest` (raison,
endormi), `ExtensionsLotE4Test` (vote de sortie), `CarteConstruiteTest` (apercu).

### Le texte adapté quand la porte était déjà là — `texte.si_deja` (lot E4, remarque 6, suite, 2026-12-03)

Le verdict du lot E4 (remarque 6) disait « déjà ouverte » au fil, mais le texte d'auteur d'une note qui n'ouvrait rien (« le mur
pivote ») s'affichait quand même. Règle, pour toute note, décidée par le serveur :

- **`si_deja`** : clé FACULTATIVE de l'effet `texte` (`MotsClesQuete::EFFETS['texte']['optionnels']`). Chaîne non vide, sans longueur
  maximale, comme `texte`. Elle remplace le texte d'auteur quand la note n'a changé AUCUNE de ses portes.
- **La frame.** Les effets qu'une même note joue (`MotsClesQuete::effetsDeFrame()`) : ceux de `alors`, à toute profondeur (`jet`,
  `sinon`, `en_ordre`), SAUF une offre, qui a sa frame à elle (jouée à son acceptation). Une frame qui ouvre ou révèle une porte
  (`MotsClesQuete::EFFETS_DE_PORTE` : `ouvrir_porte`, `reveler_porte`) lit ses textes À LA FIN (`NotesDeQuete::direLesTextes()`) ; une
  frame sans porte les lit sur le champ, comme avant.
- **La décision.** Si TOUTES les portes jouées de la frame ont été sans effet (`ouverte` ou `revelee` faux, « deja »), chaque texte
  se remplace par son `si_deja`, ou SE TAIT s'il n'en a pas — le fil garde alors la phrase du moteur (« La porte … était déjà
  ouverte »). Une porte qui a bougé garde le texte d'auteur. Une frame sans porte jouée garde son texte.
- **Le payload.** Dans `note_de_quete.effets[i]`, `texte` est le texte RETENU (vide quand il se tait) ; `si_deja` n'y figure pas. La
  narration n'est journalisée et diffusée que pour ce texte retenu. Décision écrite : dans une frame qui ouvre une porte, le texte
  passe APRÈS les effets de la frame (la porte, la salle révélée) — il attend de savoir si la porte a bougé.
- **La validation** (`ValidationCampagne`) : `si_deja` vide ou non textuel est refusé (`VALEUR_INVALIDE`, `TYPE_INVALIDE`). Il est
  refusé, chemin = la frame (`…notes.N.alors`, `…alors.k.alors` pour une offre), dans une frame qui n'ouvre ni ne révèle aucune porte :
  une clé jamais lue serait décorative. La même règle s'applique à une liste d'effets de geste et de marqueur, jouées comme une note.
- **Le constructeur** : l'éditeur de l'effet `texte` affiche « si la porte était déjà là » (`ConstructeurView.vue`, paramètres
  optionnels) ; le guide le dit (`GuideConstructeurView.vue`, notes).

Tests : `PortesVerrouilleesTest` (« remarque 6, suite » : adapté, sans `si_deja` qui se tait, porte qui bouge, validation par frame).

### La pause à la révélation d'une zone — `pause_revelation` (lot E4, remarque 2, suite, 2026-12-03)

Le verdict (remarque 2) : la liste des destinations lue avant un pas paraissait incomplète, parce qu'un pas qui fait voir un couloir
neuf ne s'arrêtait nulle part. Règle, décidée par le serveur, pour toute carte (classique : `couloirs_vus` ; RPG et arène : aucun cas,
voir plus bas) :

- **Ce qui est « neuf ».** Un pas (une case du trajet, l'arrivée EXCLUE) est une pause si, depuis cette case, on voit (`Grille::ligneDeVue()`)
  (a) une case de couloir pas encore vue, ou (b) une salle non découverte que la vue atteint par une porte OUVERTE AU DÉPART.
  Une salle entrée à pied n'a pas de cas en jeu : une salle non découverte est un obstacle de la grille de déplacement
  (`DeplacementHeros::casesInconnues()`), et la salle s'ouvre à l'arrivée (`decouvrirSalle()`).
- **Un seul point de passage.** `CouloirsVus::nouveautesDepuis(quete, x, y)` est LE calcul (lecture seule) ; `premierPasRevelant(quete,
  chemin)` le lit pas à pas et rend le premier rang ; `CouloirsVus::mettreAJour()` écrit ce même calcul après la résolution.
- **Le résolveur.** La pause tronque le trajet AVANT toute autre troncature (racines, glace, chausse-trappes, pont, glissade, labyrinthe,
  pièges) : un piège plus loin ne part pas, aucun dé ne se lance pour une case que le héros n'atteindra pas. `$x`/`$y` sont recalés sur
  la case de la pause, comme pour un autre arrêt (pas de téléportation).
- **La décision publiée.** `se_deplacer` → le résultat porte `pause_revelation: {x, y, salles, cases_couloir}` (`salles` : index des
  salles révélées par la vue, `cases_couloir` : nombre de cases de couloir neuves) SEULEMENT si le héros s'arrête réellement sur la case
  (aucun autre arrêt plus tôt), que la marche reste ouverte (`a_deplace` faux, `deplacement_restant` > 0) et que la case n'est pas
  l'arrivée demandée. `vers` = la case de la pause ; `deplacement_restant` = les points GARDÉS (le même calcul que tout pas). Le tour
  ne se clôt pas.
- **Le menu.** L'option `se_deplacer` s'intitule « Continuer à se déplacer » dès que `deplacement_restant` est posé (règle existante), et
  ses `destinations` sont RECALCULÉES sur le nouvel état : une case vue par le pas devient une destination, « continuer » est accepté.
- **Le fil.** `JournalCombat::pauseRevelation()` : « X découvre du couloir : il s'arrête pour regarder » (« une salle », « N salles », ou
  les deux liés par « et »). La carte (`/etat`) montre ce que `mettreAJour()` a vu après le pas.
- **RPG et arène.** Aucun cas en jeu : le brouillard RPG ne grandit pas en marchant (pas de `couloirs_vus` ; les salles se révèlent par une
  entrée ou une ouverture de porte, et une salle inconnue est un obstacle). `premierPasRevelant()` rend `null` hors d'une quête construite :
  le mode RPG et l'arène ne changent pas.

Tests : `DestinationsCouloirTest` (« remarque 2, suite » : la pause avec points gardés, liste recalculée, « continuer » accepté et fil ;
un pas qui ne voit rien de neuf ne s'arrête pas ; la pause qui arrête AVANT un piège caché plus loin, lequel ne part pas).

### Le catalogue des extensions (lot E3, 2026-11-28)

Aucune forme de payload ne change : `GET /constructeur/catalogues` (et l'outil MCP `catalogues`) publie des slugs de plus.
Tout est réservé au mode classique.
- **Objets** (`objets`, `tresor`, `rarete: unique`, `prix_base: 0` faute de prix imprimé, `hors_marche`) — neuf clés :
  `cle-de-cristal`, `cle-donyx`, `cle-de-cuivre`, `cle-dor`, `cle-dargent`, `cle-en-os`, `cle-de-la-voute`,
  `trousseau-de-cles` (usage unique : note `ouverture_porte` → `detruire_objet`), toutes `objet_de_quete` (retirées du
  sac en fin de quête) ; et trois objets qui TRAVERSENT les quêtes (sans `objet_de_quete`) : `amulette-etoilee`,
  `charme-lunaire`, `carte-de-glordrin` (lus par `quand.si_porte`). `Str::slug` retire l'apostrophe : « Clé d'or » →
  `cle-dor`. Une porte qui s'ouvre « à l'adjacence » avec une clé (clé de la voûte) se pose en verrou `note` + note
  `entree` + `si_porte`, pas en verrou `cle`.
- **Figures** (`monstres`, `cout: 0` — jamais tirées par une quête générée — et `Monstre::RESERVES_AU_CLASSIQUE` — jamais
  annoncées par la fiche de boîte, `CatalogueExtensions::fiches()`) : `sentinelle-de-pierre`, `momie-arcanique`,
  `voldrung`, `vilor`, `krag`, `kelvinos`, `guerrier-du-dread-delite`, `estafier-ennemi` et `arbaletrier-ennemi` (valeurs
  LUES sur la carte du mercenaire, `MercenaireSeeder::profils()` ; l'arbalétrier se pose `deplacement: 0` avec `se_rend`),
  `main-de-sorciere`. Captif `revelroot` (`captifs`, `Mercenaire::RESERVES_AU_CLASSIQUE`).
- **Pièges** : `piege-de-gaz` (`declencheur: ouverture_tresor`, `MoteurPieges::RESERVES_AU_CLASSIQUE`), posé par
  `coffres_pieges` (`degats: 1, toute_la_salle: true`, ou `degats: 2` pour le seul fouilleur). Un piège de coffre posé au
  SOL est refusé (`valeur_invalide` sur `pieges[i].slug`), comme un piège de sol posé sur un coffre.
- **Écartés, écrits** (le retrait est un choix nommé, CLAUDE.md) : les éléments dont le livret ne donne pas la
  source (Skutter Rat, Bruisers, Death's Chosen, Gor-Lethim Kar, Thief, Stranger, serviteurs elfes, Esprit de Forgrin,
  Potion of Warmth, Épée souveraine, Livre doré, nom de la clé de la planque) ; ceux qui demandent une mécanique neuve
  sont tous LIVRÉS au lot E4 (sections ci-dessus) : glissement de meuble, salle fusionnée, pièges de Sommeil, de porte et
  chausse-trappes cachées, miroirs au Charme lunaire, geste exigeant un objet porté, réveil du Gardien du réservoir, Vander,
  morsure du loup-garou, Cotte elfique, Tome, huile d'immunité, moitiés de la clé d'onyx. Le lot E4 SUITE (2026-11-29) livre
  les cinq derniers cas écartés : figures qui traversent le miroir, Frayeur par héros, chaise portée, tombe et sortie cachée,
  prospecteur escorté (section « Les miroirs que franchissent les figures… »).

### Pièges de quête — introuvables, indésarmables (lot K5d, 2026-11-16)

Plan §2.3 R6 : une quête peut dire qu'UN piège ne se trouve pas en fouillant, ou ne se désamorce pas — ce que le
catalogue dit déjà de certains pièges (`detectable: false`, `desarmable: "non"`), posé ici par l'auteur sur n'importe
lequel. `quete.pieges[]` accepte deux drapeaux facultatifs, booléens (`type_invalide` sinon) : **`introuvable`** (aucune
fouille, aucun objet, aucun sort ne le révèle ; seul le pas qui marche dessus le déclenche) et **`indesarmable`** (une
fois connu, il se saute mais ne se désamorce pas). `false` revient à les omettre.

- **Salles qu'on ne fouille pas** (fin de R6) : `quete.regles.sans_fouille: [id de salle ouverte…]` (au moins une,
  sans doublon ; `salle_inconnue` pour une salle qui n'est pas ouverte dans cette quête ; `valeur_invalide` si une note
  attend la fouille de trésor de cette salle — elle ne jouerait jamais). Un héros dans l'une d'elles ne se voit offrir
  AUCUNE fouille — zone, Parler à la pierre, trésor, trésor caché — et le résolveur refuse les quatre (422). Prédicat
  unique : `Quete::fouilleInterditeEn(x, y)`.
- Points de passage : `MoteurPieges::trouvable(entree, piege)` et `MoteurPieges::desarmable(entree, piege)` — le drapeau
  de la quête OU la carte du catalogue. Lus par la fouille, l'avertissement du Sens du piège, le menu ET le résolveur du
  désamorçage (qui ne revalidait pas `desarmable: "non"` avant ce lot).

### Choisir sa campagne au hub (fin du lot S1, 2026-11-16)

`docs/plan-mode-classique.md` §6 et §7 : un groupe classique n'est jamais dissous ; finir une campagne ramène au CHOIX
de campagne, et une campagne dont le groupe n'a pas une classe exigée est montrée GRISÉE avec sa raison. Point de
passage unique : `App\Partie\Classique\ChoixCampagne` (le choix, les classes manquantes — que le refus de départ lit
aussi —, et quand le choix est ouvert).

- **Quand le choix est ouvert** (décision écrite) : au hub, et seulement quand la campagne du groupe est **finie**
  (toutes ses quêtes jouées), **pas commencée** (`rang_quete = 1`) ou **disparue**. Une campagne en cours ne se quitte
  pas : on perdrait sa progression d'un geste.
- **`groupe.classique`** (`GET /etat`, au hub d'un groupe classique ; absent sinon) : `{campagne: {slug, titre} | null,
  rang_quete, nb_quetes, prochaine_quete: titre | null, terminee: bool, choix_ouvert: bool, choix_motif: texte | null}`.
  `choix_motif` dit pourquoi le choix est fermé (« La campagne est en cours… »).
- **`GET /api/groupes/{id}/campagnes`** (`auth:joueur`, membre actif) → `{choix_ouvert, choix_motif, campagnes: [{slug,
  titre, auteur, nb_quetes, prerequis_heros: [{slug, nom}], actuelle: bool, choisissable: bool, motif: texte | null}]}`.
  `motif` est la raison du gris : « Aucune quête : rien à jouer. », « Exige un héros de classe : Barbare. ». La
  campagne actuelle est choisissable quand elle est finie : la choisir la REJOUE depuis la quête 1.
- **`PUT /api/groupes/{id}/campagne`** `{campagne: slug}` (`auth:joueur`, joueur qui pilote un héros actif du groupe) →
  **200** `{groupe: {campagne, rang_quete: 1, nb_quetes}}`. **422** : choix fermé (`campagne`, avec `choix_motif`),
  campagne inconnue, ou grisée (son `motif`). La liste et la route lisent la même règle. Le groupe repart à la
  quête 1 ; héros, or et équipement restent ; les « prêt » sont remis à zéro. Journal `systeme` `campagne_choisie`.
  `.groupe.etat` est diffusé.
- **Refus de départ publié au hub** : `groupe.depart_possible` / `depart_motif` lisent, pour un groupe classique,
  `DemarreurQueteConstruite::refusDeDepart()` — classe exigée manquante, campagne finie. Avant, ils ne lisaient que la
  victoire d'une campagne générée : « Prêt » était offert, puis refusé. Le lancement par la table (`POST /quetes`) est
  soumis au même refus.

### Fausses portes de sortie (2026-11-16)

`quete.fausses_sorties` (facultative) : `[{x, y, cote}]`, des portes posées comme une porte de sortie — sur le mur d'une
salle ouverte, mêmes refus qu'un accès (`case_partagee`, `porte_sans_bord`, `depart_invalide`…). Règle sourcée : les
fausses portes « cannot be opened at all » (livret de base).

- **Indiscernables tant qu'on ne les a pas essayées** : `carte.acces[]` les publie avec `role: "sortie"` et le libellé
  « Porte de sortie », comme la vraie ; le menu offre au héros posté devant elle, objectif accompli, la MÊME option
  `sortir_donjon` au même libellé ; `quete.sortie.consigne` ne nomme pas le lieu (« Objectif accompli : quittez le
  donjon. »).
- **Choisie** : le résultat est `{type: "fausse_sortie", personnage_id, nom, porte: {x, y, cote}}` (fil : « … pousse la
  porte de sortie : c'est une fausse porte, peinte sur le mur — elle ne s'ouvre pas »). Le héros reste dans le donjon,
  son ACTION est dépensée (créneau de l'option). La porte est révélée pour tout le groupe (`quetes.acces.fausses_sorties[i]
  .revelee`) : publiée `role: "fausse_sortie"`, libellé « Fausse porte — elle ne s'ouvre pas », et plus offerte.
- Ce n'est pas offrir ce que le résolveur refuse : il ne refuse pas, il RÉVÈLE — l'issue de l'action.

### Sortie du donjon — en personne, case par case (2026-11-14)

En mode classique on quitte le donjon EN PERSONNE (décision de René, Q4) : ni rassemblement en salle de départ, ni vote.

- **Menu** : `{id: "sortir_donjon", libelle: "Quitter le donjon par l'escalier" | "… par la porte de sortie",
  type: "sortie_en_personne"}`, offert au héros dont c'est le tour quand la sortie est ouverte
  (`Quete::sortieDisponible()` : objectif accompli), qu'il est debout et qu'il se tient sur une **case de sortie** —
  les marches, ou la case devant la porte de sortie (`Quete::sortieDuDonjon()`). Un seul prédicat,
  `Quete::peutSortirEnPersonne()`, que le résolveur revalide (422 sinon). `quitter_donjon` (le vote) n'est jamais
  offert à un groupe classique.
- **Résolution** : le héros sort de la quête — sa ligne `etat_personnage_quete` est supprimée, comme pour un joueur
  retiré en pleine quête ; il reste dans le groupe. Résultat `{type: "sortie_en_personne", personnage_id, nom, par,
  restants, sorti: true, quete?}` ; `par` ∈ `escalier | porte`. Quand `restants` (héros debout encore dans le donjon)
  vaut 0, la quête est gagnée : `quete` porte le résultat de `terminerQuete()`. Un héros à terre resté en arrière
  n'empêche pas la fin.
- **Annonce** : « Albrecht quitte le donjon par la porte de sortie », suivie de « — plus personne ne reste dans le
  donjon » pour le dernier.
- **`quete.sortie`** : `salle_depart_requise: false`, `rassemble: true`, `absents: []`, et `consigne` =
  « Objectif accompli : quittez le donjon par l'escalier | la porte de sortie. » dès que la sortie est ouverte
  (courte à dessein : l'en-tête de la table coupait une consigne plus longue).
- **`entites[].sorti`** (bool, héros) : le héros est dans le groupe mais plus dans la quête — il l'a quittée. Il
  n'apparaît plus dans `initiative`, et sa manette affiche « Hors du donjon — tu attends que les autres en sortent ».
- Battre en retraite reste un vote, inchangé.

### Étapes de campagne fermées à un groupe classique

`App\Partie\Arene\EtapesCampagne::CLASSIQUE` (une réponse par étape, testée dans les deux sens ; refus nommé
`RefusClassique`). **Fermées** : squelette, habillage, récits, images de quête et de hub, résumé (travail d'IA) ;
génération de quête ; montée de niveau ; forge ; entraînement ; clôture ; vote de sortie ; recrutement de mercenaires
(provisoire). **Ouvertes** : adhésion, marché, dons, vote de retraite, purge, instantané, reprise, pilotage. Le
compagnon animal offert ne s'ouvre pas.

⚠ **Écart provisoire, écrit** : pas d'alliés (le recrutement est fermé à un groupe classique). Le paquet de trésor, le
monstre errant et les notes sont en service depuis le lot K3 ; le marché lit la bourse de chaque héros (« Bourse par
héros »).

## Serveur MCP du constructeur (lot P1, 2026-11-13, `docs/plan-mode-classique.md` §8 bis)

Une **IA** (Claude Code, Claude Desktop) compose une campagne construite par le protocole MCP. Ce serveur n'ajoute
**aucune règle** : chaque outil appelle le service que la route HTTP du §K1 appelle (`CampagnesConstruites`,
`CatalogueConstructeur`), avec la même validation et le même format. Un outil n'a ni sa validation ni son format. Si un
outil a besoin d'une opération que le service n'offre pas, elle s'ajoute **au service**, jamais à l'outil (lot P1 : §
« Méthodes ajoutées au service » ci-dessous).

### Transport, lancement, raccordement

- **Transport stdio seulement** : `Mcp::local('constructeur', ServeurConstructeur::class)` dans `routes/ai.php`. Aucune
  route HTTP, aucun jeton, aucune authentification : la surface d'exposition est nulle. Le HTTP ne se fera que si un
  client distant le demande (§8 bis) ; il devra alors avoir son propre middleware, **pas** `auth:joueur`.
- **Lancement** (dans le conteneur `app`) : `php -d display_errors=stderr artisan mcp:start constructeur` (le flag est
  expliqué à la puce suivante ; c'est la forme **retenue**).
- **Raccordement à Claude Code** (à écrire ici, pas à exécuter depuis une copie de travail) :
  `claude mcp add --transport stdio constructeur -- docker compose -f /home/reneg/heroquestrpg/docker-compose.yml exec -T app php -d display_errors=stderr artisan mcp:start constructeur`
- **Sortie standard = JSON-RPC et rien d'autre.** Le transport écrit chaque message sur STDOUT ; un avertissement ou un
  avis PHP imprimé là casse le protocole. Aucun `php.ini` actif ni `display_errors` n'est réglé dans l'image
  (`docker/app/Dockerfile`), donc le défaut PHP s'applique : en CLI, `display_errors=1` écrit sur STDOUT. **Mesuré le
  2026-11-13** (conteneur `php:8.3-cli` jetable, même version que le runtime) : avec `-d date.timezone=Essai/Invalide`
  (une mauvaise configuration plausible), `mcp:start` écrit `Warning: PHP Startup: Invalid date.timezone value …` sur
  STDOUT ; le validateur de lignes JSON-RPC échoue. Avec `-d display_errors=stderr`, le même avertissement part sur la
  **sortie d'erreur** et STDOUT ne contient que du JSON-RPC. D'où le flag, dans les deux commandes ci-dessus.
- **`APP_DEBUG=true`** (la valeur de `.env.example`) : d'après la lecture de `Server::handle()`, une exception qui s'échappe
  de la boucle (hors d'un outil) y est relancée, puis la console l'affiche — présumément sur STDOUT, ce qui terminerait
  la session. **Non éprouvé.** Les erreurs **des outils** ne passent pas par là : elles sont rendues en réponse
  `isError`. Risque résiduel, non traité dans ce lot.
- **Une session = un processus neuf.** `docker compose exec` lance le code tel qu'il est au moment de la connexion : après
  une modification PHP, reconnecter le serveur (`/mcp` dans Claude Code). Une session ouverte garde l'ancien code, comme
  les workers de file (`CLAUDE.md`, « Restart the queue workers »).
- **Données** : la base de la stack (production). Le serveur **lit et écrit** `campagnes_construites` et
  `quetes_construites`, et rien d'autre. Il ne touche à **aucun** groupe, personnage, joueur ni compte, **ne joue
  aucune quête** et n'a **aucun outil de suppression**.

### Instructions du serveur (texte donné au client à l'`initialize`)

Ordre conseillé : `catalogues` → `campagne_lire` (ou `campagnes`) → `campagne_ecrire`, ou `quete_ecrire` pour une seule
quête → `valider`. **Tout slug de catalogue (mobilier, monstres, pièges, terrain, classes) vient de `catalogues`** ; un
slug inventé est refusé (`catalogue_inconnu`). Une campagne se rend par quête : `campagne_lire` ne donne pas le détail des
quêtes, `quete_lire` le donne. Pour une modification ciblée d'une quête, `quete_modifier` évite de réécrire son document ;
`apercu` rend sa carte en texte, pour la relire après une écriture.

### Outils (11)

Les noms sont en français, sans accent. Chaque outil a une description en français et un schéma d'entrée typé. Les
entrées sont validées par l'outil (type, présence) ; la validation **du contenu** est celle du service.

| Outil | Entrée | Sortie (`structuredContent`, le même JSON en texte) | Service |
|---|---|---|---|
| `catalogues` | — | le corps de `GET /api/constructeur/catalogues` | `CatalogueConstructeur::payload()` |
| `campagnes` | — | `{campagnes: [Résumé…]}` | `CampagnesConstruites::lister()` |
| `campagne_lire` | `slug` (texte, requis) | le document de la campagne, **quêtes résumées** : chaque quête y est `{rang, slug, titre}` seulement | `CampagnesConstruites::lireSommaire()` |
| `quete_lire` | `campagne`, `quete` (slugs, requis) | le **document complet** d'UNE quête (l'objet `quete` du §K1) | `CampagnesConstruites::lireQuete()` |
| `apercu` | `campagne`, `quete` (slugs, requis) | la carte de la quête **en texte** (`text`, sans `structuredContent`) : une ligne par rangée de cases, puis `Légende :` ; erreur d'usage si campagne ou quête inconnue, erreur si le document ne passe plus la validation | `CarteConstruite::apercu()`, sur `CampagnesConstruites::lireQuete()` et `lire()` |
| `campagne_ecrire` | `document` (objet, requis) | crée ou remplace la campagne entière : `{enregistree: true, campagne: Résumé}` ou `{enregistree: false, refus: [...]}` | `CampagnesConstruites::enregistrer()` |
| `quete_ecrire` | `campagne` (slug), `quete` (objet, requis), `rang` (entier ≥ 1, facultatif) | même forme que `campagne_ecrire` | `CampagnesConstruites::ecrireQuete()` |
| `quete_modifier` | `campagne`, `quete` (slugs, requis), `operations` (liste d'au moins une opération `{op, chemin, valeur}`, requise) | même forme que `quete_ecrire` : `{enregistree: true, campagne: Résumé}` ou `{enregistree: false, refus: [...]}` | `CampagnesConstruites::ecrireQuete()`, après application des opérations sur une copie |
| `valider` | `document` (objet, requis) | `{refus: [...]}` — **rien n'est enregistré** ; liste vide = valide | `CampagnesConstruites::valider()` |
| `exporter` | `slug` (texte, requis) | le document plus `empreinte` (le fichier de l'export §K1) | `CampagnesConstruites::exporter()` |
| `importer` | `document` (objet, requis ; `empreinte` acceptée et vérifiée) | même forme que `campagne_ecrire` | `CampagnesConstruites::importer()` |

- **`Résumé`** : celui du §K1 (`slug, titre, auteur, mention, version_format, empreinte, nb_quetes, mise_a_jour`).
- **`refus`** : la forme du §K1, `[{chemin, code, message}]`, les mêmes codes, en français.
- **`quete_ecrire`** : remplace la quête **de même slug** — sans `rang`, à sa place ; avec `rang`, à ce rang (la quête est
  alors déplacée). Une quête **nouvelle** s'insère à `rang` (1 = première), sinon à la fin. Le `rang` vaut de 1 au nombre
  de quêtes **après retrait** de la quête remplacée, plus 1 ; hors de cet intervalle, erreur d'usage (ci-dessous).
  La campagne **entière** est ensuite enregistrée par `enregistrer()` : revalidée, et un refus n'écrit **rien**. Les
  chemins de refus sont ceux de la campagne (`quetes.2.monstres.0.slug`).
- **`quete_modifier`** : modifie UNE quête sans renvoyer son document. `operations` est une liste ordonnée d'au moins
  une opération (une liste vide est refusée). Chaque opération est `{op, chemin, valeur}`, vocabulaire FERMÉ :
  - `op` : `ajouter` (ajoute `valeur` à la fin de la liste désignée), `retirer` (retire l'élément d'index désigné, par
    exemple `monstres.2` ; **sans** `valeur`), `remplacer` (remplace la valeur désignée). `valeur` est exigée par
    `ajouter` et `remplacer`, et `null` est une valeur : `remplacer` la met dans `sortie`, `monstre_errant`, `recompense`.
  - `chemin` : pointé, relatif à la quête (`monstres`, `monstres.2`, `titre`, `fin.libelle`, `depart`). Une clé inconnue
    d'une opération est refusée, jamais ignorée. `slug` ne se change pas par une opération (`quete_ecrire` pour une autre
    quête).
  - Les opérations s'appliquent dans l'ordre, sur une COPIE de la quête. La campagne est ensuite enregistrée par
    `ecrireQuete()` sans `rang` : la quête garde sa place, et la campagne est revalidée. Un refus de validation n'écrit
    **rien** et rend ses chemins (`quetes.N.…`), comme `quete_ecrire`.
  - Une opération fautive (chemin absent, index hors de la liste, `op` inconnu, `ajouter` sur autre chose qu'une liste,
    `valeur` absente ou en trop) est une **erreur d'usage** qui nomme son rang : « Opération n°2 : … ». Les opérations
    sont toutes contrôlées avant toute écriture : une opération fautive en 2e place n'écrit pas la 1re.
  - **Au service, pas à l'outil** : les opérations vivent dans `App\Partie\Classique\OperationsDeQuete`, appliquées et
    enregistrées par `CampagnesConstruites::modifierQuete()` ; l'outil ne porte que l'entrée et la réponse.
  - **Clé facultative** : `notes` peut être visée même quand la quête n'en a pas (`ajouter` une première note) ;
    restée vide, elle n'est pas écrite dans le document.
- **`apercu`** : rend la carte d'une quête en TEXTE, sans `structuredContent`. Une ligne par rangée de cases, puis
  `Légende :` avec une ligne par élément (slug et case). Symboles : `.` sol, `#` roche (bloc, salle fermée), `+` porte
  normale, `?` porte secrète (son côté est dans la légende : un bord de case ne se trace pas), `<` entrée, `>` sortie
  (si elle est distincte), `M` monstre, `m` meuble (toute son emprise), `^` piège, `~` terrain. C'est la carte produite
  par `CarteConstruite::produire()`, celle que le moteur jouera. Lecture seule. Une campagne enregistrée avant un
  contrôle ajouté depuis peut ne plus passer la validation : `apercu` rend alors une erreur
  (« Document refusé, aucune carte produite : … »), pas une carte.
- **Un refus de validation n'est PAS une erreur de protocole** : il est rendu dans la réponse, **sans** `isError`, pour
  que l'IA le lise et corrige. `enregistree: false` signale qu'il n'y a rien à relire en base.
- **`campagne_ecrire` refuse la clé `empreinte`** (`cle_inconnue`) : un fichier exporté passe par `importer`, qui la vérifie
  puis la retire. Le contrat du §K1 ne change pas.
- **Une erreur d'usage** est une réponse `isError: true` avec un message en français, pour : campagne introuvable
  (« Aucune campagne construite « … ». »), quête introuvable (« La campagne « … » n'a pas de quête « … ». »), `rang` hors
  de son intervalle, champ requis absent ou de mauvais type, opération fautive de `quete_modifier` (nommée par son rang),
  document d'`apercu` qui ne passe plus la validation.
- **Une réponse trop longue est tronquée côté client** : c'est pourquoi `campagne_lire` ne rend pas les quêtes en entier.
  `exporter` et `importer` rendent le document entier, et seront le premier endroit à surveiller si une campagne grossit.

### Méthodes ajoutées au service (lot P1)

- `CampagnesConstruites::lireSommaire(string $slug): array` — le document, `quetes` réduit à `[{rang, slug, titre}]`.
  Lève `ErreurConstructeur` si la campagne n'existe pas.
- `CampagnesConstruites::lireQuete(string $campagne, string $quete): array` — l'objet `quete` du document source. Lève
  `ErreurConstructeur` si la campagne ou la quête n'existe pas.
- `CampagnesConstruites::ecrireQuete(string $campagne, array $quete, ?int $rang = null): CampagneConstruite` — la logique
  de remplacement ou d'insertion ci-dessus, puis `enregistrer($document, $campagne)`. Lève `ErreurConstructeur` (campagne
  introuvable, `rang` hors bornes) ou `RefusCampagne` (validation, rien écrit).
- `App\Partie\Classique\ErreurConstructeur` (`RuntimeException`) : une demande qui ne peut pas être exécutée. Trois
  constructeurs nommés (`campagneInconnue`, `queteInconnue`, `rangHorsBornes`), messages en français.

### Serveur, registre, tests

- Classe `App\Mcp\ServeurConstructeur` (`Laravel\Mcp\Server`) ; outils dans `App\Mcp\Outils\` (une classe par outil, nom
  `Outil…`).
- **Registre dans les deux sens** (test `tests/Feature/Classique/Mcp/RegistreTest.php`) : chaque classe d'outil de
  `app/Mcp/Outils/` est déclarée sur le serveur, chaque outil déclaré existe et est servi par `tools/list`, et chaque outil
  déclaré a son fichier de test `Outil<Nom>Test.php`.
- Tests : `tests/Feature/Classique/Mcp/` — un fichier par outil, sur `Tests\Feature\Classique\DocumentExemple` (contenu
  inventé) ; les aides de test du paquet (`Server::tool()`, `Server::tools()`).

### Essai réel du transport stdio (2026-11-13, hors Pest)

Conteneur `php:8.3-cli` jetable, base **sqlite fichier** migrée et semée (les cinq catalogues : 12 classes, 21 meubles,
97 monstres, 16 pièges, 18 terrains) dans un dossier temporaire de la copie de travail. Aucune connexion à la base de la
stack. Entrée : `initialize`, puis la notification `notifications/initialized`, puis `tools/list`, puis `tools/call`
de `catalogues`. Vérifié : chaque ligne de la sortie standard est un objet JSON-RPC 2.0 valide ; la notification ne
produit aucune réponse ; la sortie d'erreur est vide.

Résultat : 3 lignes sur STDOUT, toutes valides (ids 1, 2, 3). `tools/list` rend les neuf noms ci-dessus ; `catalogues`
rend 12 classes et 97 monstres, sans erreur.

Témoin (même essai, `-d date.timezone=Essai/Invalide`) : sans `display_errors=stderr`, STDOUT contient en plus
`Warning: PHP Startup: Invalid date.timezone value …`, et la validation échoue ; avec le flag, STDOUT reste propre.

### Commandes retenues

- Lancement : `php -d display_errors=stderr artisan mcp:start constructeur`
- Raccordement : `claude mcp add --transport stdio constructeur -- docker compose -f /home/reneg/heroquestrpg/docker-compose.yml exec -T app php -d display_errors=stderr artisan mcp:start constructeur`

**Écart avec la demande initiale** : la commande de raccordement ajoute `-d display_errors=stderr` (la version sans flag
est celle du plan §8 bis). Motif : le témoin ci-dessus. Non vérifié ici : le raccordement réel (`docker compose exec`
contre la stack), interdit dans ce lot ; à confirmer au premier `/mcp`.
