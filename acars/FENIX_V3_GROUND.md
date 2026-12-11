# Hermès — frein de parc et cales Fenix A32X V3

## Principe

Le frein de parc **physique** et les cales de roues sont deux observations distinctes.
Hermès ne modifie jamais les variables du simulateur pour contourner les
contrôles. Sur Fenix A319/A320/A321 uniquement, l'état `StandSecured`
est vrai si au moins une observation vaut vrai :

- `BRAKE PARKING POSITION` (SimConnect) ou offset FSUIPC `0x0BC8` :
  frein standard ;
- `L:S_MIP_PARKING_BRAKE` : levier de frein Fenix ;
- `L:B_CONFIG_CHOCKS` : cales de roues Fenix.

Pour les autres avions, seul le frein de parc standard est accepté.
Les valeurs absentes sont `null`, jamais considérées comme `true`.

## Transport des variables

- **SimConnect MSFS 2020 SU12+ / MSFS 2024** : lecture native en
  lecture seule, sur la connexion déjà ouverte, une fois par seconde.
  Les deux LVars sont demandées séparément des variables de vol afin
  qu'un échec ne coupe pas la télémétrie. Les valeurs de plus de 5 s
  ne sont pas utilisées et sont réinitialisées au changement d'avion.
- **FSUIPC7 en secours** : lecture des LVars via `MSFSVariableServices`
  (nécessite le WASM FSUIPC et la bibliothèque native `FSUIPC_WAPID.dll`
  accessible depuis l'application). Pour éviter d'activer cette liaison
  native sur tous les simulateurs, elle est **désactivée par défaut**.
  Définir `HERMES_FENIX_FSUIPC_LVARS=1` avant de lancer Hermès pour
  tester ce mode. En cas d'échec, les champs restent indisponibles et
  le frein standard continue à fonctionner. Hermès retente une initialisation
  WASM échouée au plus toutes les 15 secondes. Si le service tourne mais
  que les deux variables Fenix sont absentes, il demande une nouvelle
  découverte des LVars au plus toutes les 30 secondes. Ces opérations
  ne garantissent pas que la version installée du Fenix les expose.
- Ne pas forcer SimConnect et FSUIPC à être tous deux actifs pour
  collecter la même télémétrie. La connexion principale reste celle
  choisie par `SimulatorConnectorHub`.

## Règles de sécurité

- **START** : avion au sol, stationnement confirmé, vitesse sol
  strictement inférieure à 2 kt et moteurs arrêtés (si leurs états
  sont remontés). Une valeur `null` de stationnement bloque START hors exception temporaire ci-dessous.
- **IN** : après `TAXI_IN`, au sol, vitesse sol strictement inférieure
  à 2 kt, stationnement confirmé et stable au moins 15 secondes.
- **OUT** : ne déclenche pas OUT à basse vitesse si le stationnement
  est toujours confirmé. La transition de roulage à 5 kt garde
  l'ancien mécanisme de récupération d'un OUT manquant.
- **Ne jamais** enregistrer une cale comme frein de parc serré.
  Le statut brut `ParkingBrake` conserve sa valeur réelle.

## Hotfix 1.0.48 — exception temporaire

Sur Fenix A319/A320/A321 détecté par la télémétrie, START et IN peuvent
être validés sans frein/cales confirmés uniquement si l'avion est au sol,
sa vitesse est connue et comprise entre 0 et moins de 1 kt, et au moins
deux états moteurs sont disponibles et tous arrêtés. IN conserve son
délai de 15 secondes ; mouvement ou redémarrage moteur invalide
l'exception. Les valeurs brutes et StandSecured restent inchangés.
Les autres appareils conservent leurs contrôles habituels.
Cette exception ne certifie pas l'immobilisation physique ; le pilote
doit toujours sécuriser l'avion dans le simulateur.

## Si Hermès affiche « Fenix : indisponible · cales : indisponibles »

Ce statut signifie que le connecteur n'a **pas confirmé** les valeurs des
deux LVars Fenix. Il ne faut pas le remplacer artificiellement par « serré ».

1. Dans Hermès, relever le **connecteur actif** : SimConnect ou FSUIPC7.
2. Avec **SimConnect** : démarrer MSFS, charger entièrement le Fenix V3,
   attendre la fin de son initialisation puis refaire le test frein/cales.
   Vérifier que l'identité de l'avion est bien « Fenix A319/A320/A321 ».
   Une variable non reçue ou une identité non reconnue reste indisponible.
3. Avec **FSUIPC7** : la lecture des LVars est désactivée par défaut.
   Installer et activer le module WASM FSUIPC7 dans le bon MSFS
   (2020 ou 2024), vérifier l'accès à `FSUIPC_WAPID.dll`, puis définir
   `HERMES_FENIX_FSUIPC_LVARS=1` **avant** de démarrer Hermès.
   Un changement de variable d'environnement exige son redémarrage.
4. Comparer le levier cockpit et les cales EFB en effectuant **OFF → ON**
   séparément pour chaque état. Si les deux restent indisponibles,
   collecter le connecteur, la version Fenix, le simulateur et les traces
   de diagnostic : la compatibilité des LVars avec cette version reste à
   vérifier sur une machine réelle.

**Important :** le choix SimConnect et le secours FSUIPC7 ne doivent pas
être lancés ensemble par défaut. Le texte « lecture FSUIPC facultative non
disponible » n'est pas la preuve que FSUIPC7 est en panne ; le secours
peut simplement être désactivé.

## Procédure de validation sur Fenix V3

1. Noter le connecteur actif dans les diagnostics Hermès.
2. À l'arrêt, moteurs éteints et cales retirées, serrer puis desserrer
   le frein. Vérifier dans le prévol que les deux lectures sont cohérentes
   ou identifier la divergence avec le frein standard.
3. Frein desserré, poser les cales via l'EFB Fenix : le stationnement
   doit être validé **si** la variable `B_CONFIG_CHOCKS` est bien
   remontée par la version installée.
4. Retirer les cales, relâcher le frein, rouler : un unique OUT doit
   être enregistré.
5. À destination, finir le roulage, poser les cales ou serrer le frein ;
   l'événement IN ne doit apparaître qu'après 15 secondes à moins de 2 kt.
6. Refaire le test sur un avion générique pour vérifier que des
   données Fenix ne valident jamais son stationnement.

Le bon fonctionnement des LVars avec la **V3** et la fraîcheur des
données FSUIPC/WASM restent à valider sur une machine Windows avec MSFS.
La compilation/test automatisé ne remplace pas ce contrôle réel.

## Vérification sur MSFS 2024 avec FSUIPC7

1. Charger le Fenix A319/A320/A321 jusqu'au cockpit et laisser finir
   l'initialisation. Lancer ensuite FSUIPC7 et vérifier « Connected ».
2. Dans FSUIPC7, ouvrir **Add-ons > WASM > List Lvars** ou
   **Reload & List Lvars**. Rechercher exactement
   `S_MIP_PARKING_BRAKE` et `B_CONFIG_CHOCKS`. Si elles n'apparaissent
   pas ici, Hermès ne peut pas les deviner.
3. Vérifier la présence du module WASM dans le bon dossier Community
   MSFS 2024, et de `FSUIPC_WAPID.dll` accessible à Hermès (répertoire
   de l'exécutable ou chemin PATH Windows).
4. **Fermer Hermès**, puis le lancer avec la variable d'environnement
   `HERMES_FENIX_FSUIPC_LVARS=1` déjà définie dans **le même processus
   parent**. Un réglage dans un terminal séparé ne modifie pas un Hermès
   déjà ouvert.
5. Attendre au moins une trentaine de secondes, serrer/desserrer le frein
   et poser/retirer les cales indépendamment. Vérifier les deux états
   dans le prévol. S'ils restent « indisponible », récupérer les traces
   Windows d'Hermès et la liste WASM des LVars.

Ne pas remplacer une valeur absente par « frein serré » et ne pas
court-circuiter les contrôles START/IN. Un connecteur FSUIPC7 marqué
« Connected » n'implique pas que le pont WASM soit opérationnel.
