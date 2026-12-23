# CatalogAssistant

Fiches produits depuis les fichiers d'un fournisseur. Le module range ces fichiers en une seule table de travail, la fait importer par CsvImporter, et respecte les corrections faites à la main sur les fiches.

Il s'appuie sur CsvImporter 2.1 ou plus : lecture des classeurs xlsx, déclinaisons, règles de transformation, événements d'écriture. Cette version est une alpha.

## Ce que cette version livre

Livré :

- le modèle fournisseur et son dépôt en base ;
- la reconnaissance d'un dépôt de fichiers par ses en-têtes et ses noms ;
- la fusion de plusieurs fichiers, en largeur ou en format long, en un fichier de travail ;
- l'import de ce fichier par CsvImporter, en simulation ou pour de bon ;
- le respect des corrections manuelles, l'état des fiches créées et leur mise hors ligne ;
- l'événement `ProductSheetWrittenEvent`, pour un module de projet ;
- l'analyse d'un fichier inconnu par l'IA, qui propose un modèle fournisseur, et les questions posées au marchand quand elle n'est pas sûre ;
- la rédaction des textes des fiches et leur traduction dans les langues cochées, en tâche de fond, avec estimation du coût, pause et reprise ;
- le référentiel de caractéristiques : choix des caractéristiques utiles, rapprochement avec celles de la boutique, noms et valeurs traduits ;
- les écrans du back-office, du dépôt des fichiers à la mise en ligne des fiches (section « Back-office ») : dépôt, analyse, questions, référentiel, simulation, import, rédaction, relecture par gabarit, corrections en place, mise en ligne, suppression d'un modèle ;
- le droit `admin.catalogassistant.publish`, la purge des dépôts et l'événement `SheetsPublishedEvent`.

Les écrans s'appuient sur les services PHP décrits plus bas, qui restent utilisables seuls.

## Prérequis

- Thelia 3.3.0 ou plus.
- CsvImporter 2.1.0 ou plus, actif ; 2.1.1 pour un fournisseur de plusieurs milliers de références, dont le profil dépasse 64 Ko.
- L'activation crée les tables quand le module n'en a aucune. Une base qui n'en a qu'une partie n'est pas complétée : le script d'installation supprime les tables avant de les recréer.
- Après une mise à jour du module : `php Thelia module:refresh` joue les scripts de `Config/update/`, qui peuvent être rejoués sans risque. Thelia ne régénère pas les classes Propel d'un module déjà actif : quand la version ajoute une table (c'est le cas de la 1.0.1 et de la 1.1.0), déplacer `var/propel/<env>` puis lancer `php bin/console cache:clear`, sinon la page d'un dépôt répond en erreur (`ImportRunTableMap` introuvable). Redémarrer ensuite les workers (`php bin/console messenger:stop-workers`), qui gardent l'ancien code en mémoire.
- Pour les fonctions d'IA (analyse, rédaction, traduction, caractéristiques) : la couche IA de Thelia activée, une connexion à un fournisseur, et un modèle affecté à chaque gamme utilisée. La fusion, l'import et les corrections manuelles n'en ont pas besoin.
- Pour l'analyse d'un dépôt, la simulation, l'import, la préparation du référentiel de caractéristiques et la rédaction : un worker qui consomme la file `async_heavy` de Messenger, comme pour un import (`php bin/console messenger:consume async_heavy`). Sans lui, ces tâches restent en attente ; l'écran le dit après une minute.

### Les cinq usages d'IA

Chaque appel passe par la passerelle IA du cœur, sous un de ces usages. Dans les réglages IA de Thelia, chacun doit être actif et avoir un modèle : celui de sa gamme, ou un modèle épinglé pour lui seul. Le modèle doit savoir rendre une sortie structurée.

| Usage | Gamme | Sert à |
|---|---|---|
| `catalogassistant.file_analysis` | Advanced | lire un fichier inconnu et proposer un modèle |
| `catalogassistant.value_matching` | Fast | rapprocher familles, valeurs d'attribut et produits nouveaux des catégories et attributs de la boutique |
| `catalogassistant.product_writing` | Standard | rédiger les textes des fiches |
| `catalogassistant.product_translation` | Fast | traduire les textes des fiches |
| `catalogassistant.feature_reference` | Advanced | choisir, rapprocher et traduire les caractéristiques |

La description de chaque usage, telle que la montre le registre des usages d'IA, se traduit par le catalogue du module (`I18n/fr_FR.php`, `I18n/en_US.php`, domaine `catalogassistant`) : un usage de plus demande sa phrase dans les deux fichiers.

En plus des budgets de Thelia, le module a son propre plafond de dépense, le réglage `ai_monthly_ceiling`, sur la page d'accueil de l'assistant (droit de modification du module) : la dépense maximale par mois civil, tous ses usages d'IA confondus, en dollars US. Le défaut est de 2 ; vide ou `0` : pas de plafond propre ; les décimales s'écrivent avec une virgule ou un point. La dépense est lue dans le journal d'usage de l'IA de Thelia, appels en échec mais facturés compris, et affichée en face du plafond. Le plafond est contrôlé avant chaque appel, second essai compris. Le coût d'un appel n'est connu qu'une fois terminé : un appel passe tant que le plafond n'est pas atteint et peut le dépasser de son propre coût (des traitements simultanés, chacun du leur). Au plafond, le travail déjà fait est gardé ; il se reprend après avoir relevé le plafond, ou le mois suivant (raison `monthly_ceiling_reached`).

Quand la passerelle refuse l'appel (usage inactif ou sans modèle, modèle sans sortie structurée, budget épuisé, trop de requêtes, fournisseur injoignable, garde-fou, juridiction refusée, réponse inutilisable deux fois de suite), le module lève `Ai\AiCallFailed` avec un message clair pour le marchand, un `reason` et un `retryLater`. Rien n'est écrit pour une analyse ou un référentiel. Une rédaction se met en pause quand un nouvel essai peut aboutir (budget, requêtes, fournisseur), et s'arrête avec le motif sinon ; ce qui est déjà écrit reste écrit.

Ce sont des usages d'administration. Un budget mensuel d'usage à 0 (ou vide) veut dire que l'usage n'a pas de limite propre : seul le plafond mensuel global des réglages IA s'applique, s'il est posé. Pour bloquer un usage, il faut le désactiver, pas mettre son budget à 0.

## Back-office

### Où le trouver

L'assistant est dans le menu Outils du back-office, et sur la page Outils (carte « Assistant catalogue »), à l'adresse `/admin/catalog-assistant`. L'entrée n'apparaît que pour un profil qui a le droit de lecture du module.

### Le parcours

1. Dépôt : le marchand choisit un fournisseur connu, ou nomme un nouveau fournisseur, et envoie ses fichiers.
2. Reconnaissance : la page du dépôt dit si les en-têtes et les noms de fichiers correspondent à un modèle, à deux (le marchand choisit) ou à aucun.
3. Analyse, en tâche de fond : l'IA lit le dépôt (voir « Analyse d'un fichier inconnu et questions »).
4. Questions : le marchand répond, accepte en bloc ce qui dépasse le seuil de certitude, puis termine la série. Pour un nouveau fournisseur, le modèle n'est enregistré, et le dépôt rattaché à lui, qu'à ce moment.
5. Référentiel de caractéristiques : préparation en tâche de fond, relecture, application.
6. Simulation dans CsvImporter, sans rien écrire.
7. Import réel, lancé depuis l'assistant.
8. Rédaction des textes et traductions, en tâche de fond.
9. Relecture des fiches par gabarit, validation, corrections.
10. Mise en ligne.

Aux dépôts suivants d'un même fournisseur, le marchand peut aussi mettre hors ligne les produits que ses fichiers ne contiennent plus (voir « Produits absents du dernier fichier »).

### Les écrans

- Liste des modèles (page d'accueil de l'assistant) : un modèle par ligne, avec son nombre de fiches, celles à vérifier, la date de son dernier dépôt, le lien vers ses réglages, et la suppression. Le bouton « Nouveau dépôt » mène au dépôt.
- Dépôt : formulaire d'envoi, puis page du dépôt qui porte la reconnaissance, l'état de l'analyse (reprise possible après un échec ou si le worker est mort), le lien vers les questions, la simulation et l'import. Pour un fournisseur inconnu, le formulaire d'analyse porte l'arbre des catégories de la boutique : le marchand coche celles que l'assistant ne doit jamais proposer, ni rien en dessous (voir « Analyse d'un fichier inconnu et questions »). La page se rafraîchit seule, une durée bornée, tant qu'une tâche tourne. Elle ne lance rien en s'ouvrant.
- Réglages d'un modèle (lien « Réglages » de la liste, `/admin/catalog-assistant/model/{id}/settings`) : les catégories écartées de l'analyse, le mode de rédaction (`rewrite`, `translate`, `verbatim`), le guide de rédaction (4 000 caractères au plus) et les exemples (trois au plus : une case remplie ajoute un exemple, une case vidée le retire). La lecture demande le droit de lecture, l'enregistrement celui de modification, avec jeton. Un refus des constructeurs du modèle (mode inconnu, trop d'exemples, texte trop long) est affiché tel quel et ne change rien ; plus de 100 catégories cochées sont refusées de même. L'enregistrement est refusé, comme la suppression, tant qu'une rédaction, une analyse, une préparation du référentiel ou un import tourne pour le modèle ; le modèle est relu sous verrou, donc ce qu'un worker vient d'y écrire est conservé. Le JSON du modèle porte les mêmes réglages pour qui les écrit en lot.
- Questions : un tableau colonne, champ proposé, trois exemples du fichier, puis les questions ouvertes (les catégories et valeurs à créer ou peu sûres sont toutes demandées, le reste se partage 20 places). Le marchand répond une par une, accepte en bloc, ou termine la série en acceptant ce qui reste.
- Référentiel de caractéristiques : les caractéristiques du fournisseur, ce que l'IA propose (garder, écarter, caractéristique de la boutique, noms et valeurs traduits), à corriger avant d'appliquer. Quand le modèle ne lit aucune caractéristique (aucune colonne marquée caractéristique, aucun fichier en format long, aucune décision déjà prise), une proposition vide le dit au lieu de ne rien afficher. Les motifs de l'IA sont écrits dans la langue du back-office de l'admin qui lance la préparation. Le décompte « gardées / écartées » n'apparaît qu'une fois des décisions appliquées. Choisir le dépôt à lire lance la préparation en tâche de fond. Le formulaire prend en option une table de correspondance (CSV ou xlsx, voir « Référentiel de caractéristiques »).
- Rédaction : langues à traduire, estimation du coût (marquée estimée sans historique), case de confirmation, progression du dernier lancement, reprise d'un lancement en pause, échoué ou périmé.
- Relecture : un onglet par gabarit (plus « sans gabarit »), un filtre de statut, 50 fiches par page. Chaque fiche montre son extrait, sa description complète dans un dépliant, sa catégorie, sa marque, ses caractéristiques, le nombre de déclinaisons, et les champs à vérifier avec leur motif.
- Mise en ligne : par gabarit ou pour tous, avec confirmation.

Les langues s'affichent par leur nom (« Français »). Une dépense estimée s'écrit en dollars, devise des coûts d'IA, à deux décimales (« < 0,01 $ » sous un centime). Le formulaire « Corriger » de la relecture montre le nom de la catégorie, de la marque et du gabarit.

Les écrans ne font aucun appel à l'IA en s'ouvrant. Les écritures sont des formulaires POST avec jeton de sécurité, et chaque action est inscrite au journal d'administration.

### Droits

Le droit du module (Profils, ligne CatalogAssistant) se règle en trois niveaux :

- lecture : voir toutes les pages ;
- création : déposer, choisir les catégories écartées et lancer l'analyse, répondre aux questions et terminer la série, préparer (avec sa table de correspondance), corriger et appliquer le référentiel, simuler ;
- modification : importer pour de bon, lancer et reprendre la rédaction, régler un modèle (catégories écartées, rédaction), supprimer un modèle.

La ressource `admin.catalogassistant.publish`, à donner à part dans Profils en modification, commande valider, tout valider, corriger une fiche, mettre en ligne, cocher la mise hors ligne des produits absents et remettre en ligne un produit retiré. Supprimer un produit retiré demande le droit de suppression sur les produits de la boutique. Le droit de modification du module ne la remplace pas : un profil qui a tous les droits du module sans cette ressource voit la relecture, sans pouvoir agir. Elle est créée à l'activation du module (et à sa mise à jour), sans accès pour les profils existants ; seul le super-administrateur l'a d'emblée.

L'aperçu de la simulation et le rapport de l'import s'ouvrent dans CsvImporter (page du job) : ils demandent en plus le droit de lecture de CsvImporter.

### Le dépôt

- De 1 à 100 fichiers, extensions `csv`, `txt`, `tsv` ou `xlsx`. 128 Mo au plus par fichier, 2 Go par dépôt, 200 colonnes au plus par feuille. Pour un nouveau fournisseur, un nom de 1 à 100 caractères, unique parmi les modèles.
- Chaque fichier est lu à l'envoi, avec ses en-têtes. Un fichier illisible, vide, ou trop large est refusé, et rien n'est gardé. Pour un classeur, les feuilles que l'import lira sont toutes ouvertes à l'envoi : celles que le modèle nomme pour un fournisseur connu, toutes (50 au plus) pour un nouveau fournisseur.
- Un envoi HTTP est borné par PHP : `max_file_uploads` fichiers (20 par défaut) et `post_max_size` octets. PHP laisse tomber sans bruit les fichiers au-delà du premier, et rend un corps vide au-delà du second : l'écran du dépôt dit les deux plafonds du serveur, et un corps trop gros est annoncé comme tel (et non comme un jeton invalide). Un dépôt de plusieurs dizaines de fichiers se fait donc en plusieurs envois : les premiers fichiers à la création, les autres par « Ajouter des fichiers » sur la page du dépôt, un paquet de `max_file_uploads` fichiers au plus à chaque fois.
- Les écrans « Nouveau dépôt » et « Ajouter des fichiers » prennent tous les fichiers d'un coup, par glisser-déposer ou par le bouton. Chaque fichier devient une carte (icône, nom, taille) ; un fichier d'un type non pris, trop lourd, en double dans la sélection ou qui ne tient plus dans le dépôt est refusé dans le navigateur, avec son motif, avant tout envoi. Les fichiers acceptés partent en paquets de 20 fichiers et 100 Mo au plus : le premier paquet crée le dépôt, les suivants s'y ajoutent, puis la page du dépôt s'ouvre. Si un paquet échoue, l'envoi s'arrête, la page dit quels fichiers sont passés et lesquels non, et le marchand complète depuis la page du dépôt. Sans JavaScript, le formulaire reste un envoi simple, limité à un paquet.
- Les plafonds annoncés sur les écrans sont ceux que le serveur accepte (le plus bas du module et des réglages PHP `upload_max_filesize` et `post_max_size`), et les tailles s'écrivent avec les unités et la virgule de la langue de l'interface. Le formulaire de création sans JavaScript porte un numéro d'envoi à usage unique, réservé avant le stockage des fichiers : un double clic ne crée qu'un dépôt, même avec un gestionnaire de session sans verrou. Un envoi tué en plein stockage laisse son numéro « en cours » jusqu'au rechargement de la page.
- Un premier paquet renvoyé après la perte de sa réponse (même numéro d'envoi) mène au dépôt déjà fait, sans en créer un second. Ajout (`POST /admin/catalog-assistant/deposit/{id}/files`) et retrait d'un fichier (`POST …/files/{index}/delete`, confirmation, le dernier fichier ne se retire pas) : droit de création, jeton. Permis tant que le dépôt n'a ni analyse en attente, en cours ou terminée, ni préparation du référentiel en cours, ni simulation, ni import ; l'écran n'offre alors plus rien et le service refuse (« Files can no longer be added to this deposit. »). Un échec d'analyse ou une analyse dont le worker est perdu ne ferme pas le dépôt. Un ajout passe les mêmes contrôles que le premier envoi (extension, taille, en-têtes, 200 colonnes) et les plafonds comptent les fichiers déjà là ; un seul fichier refusé refuse tout l'envoi, et rien n'est gardé. Un fichier de même contenu (sha256) qu'un fichier du dépôt, ou d'un autre fichier du même envoi, est écarté sans erreur, et le message dit combien. Ajouts et retraits se font sous le verrou de la ligne du dépôt (celui que prend le lancement d'une analyse) : deux envois à la fois, ou un envoi et le début d'une analyse, ne se mêlent pas. Le lancement d'une préparation du référentiel de caractéristiques prend ce verrou avant celui du modèle, et la simulation le garde le temps de la fusion : aucun ajout ni retrait ne passe pendant qu'elle lit les fichiers. L'import contrôle et prend le dépôt sous le même verrou ; une fois pris, le dépôt est fermé aux changements de fichiers.
- Les fichiers sont rangés dans `var/catalog-assistant/deposits/<identifiant>/` (hors docroot), dossier en 0700, fichiers en 0600 sous un nom aléatoire. Le nom d'origine est gardé en base, pour reconnaître le dépôt et pour les messages.
- Purge : un dépôt plus vieux que le réglage `deposit_retention_days` du module est supprimé, fichiers compris. Le délai se règle sur la page d'accueil de l'assistant (droit de modification du module), de 0 à 3650 jours. Le défaut est de 7 jours ; `0` garde tout ; une valeur absente, non numérique, négative ou de plus de quatre chiffres vaut le défaut. La commande `php bin/console catalog-assistant:purge-deposits` la lance à la main. Le planning de la boutique la lance chaque jour à 03:45 : la variable d'environnement `CATALOG_ASSISTANT_SCHEDULE_PURGE` donne une autre expression cron, vide elle retire la tâche. Un worker doit consommer `scheduler_thelia`.
- La purge épargne un dépôt sur lequel quelque chose travaille : analyse ou préparation du référentiel en attente ou en cours avec un worker vivant, import en attente ou en cours, import qui vient de prendre le dépôt. Il part à une purge suivante.

### L'import réel

Le bouton d'import est dans la page du dépôt, avec une case de confirmation. Il refuse tant que :

- le dépôt n'a pas de simulation, ou qu'elle n'est pas terminée ;
- la simulation date de plus de 24 heures ;
- une question sur une catégorie, une valeur d'attribut ou un prix d'achat du fournisseur attend encore sa réponse (la page du dépôt en donne le nombre, avec un lien vers chaque série concernée) ;
- les fichiers ou le modèle ont changé depuis la simulation (empreinte des fichiers et du modèle) ;
- un import de ce dépôt est déjà en attente, en cours ou terminé (seul un import échoué se relance) ;
- la simulation ne crée et ne met à jour aucun produit et ne charge aucune image (les images à charger comptent comme une écriture), et l'import n'aurait ni produit à retirer (case cochée) ni produit retiré à reprendre : l'écran n'offre pas l'import et dit combien de lignes sont refusées ou inchangées. Un import terminé qui n'a rien écrit le dit aussi, et n'offre plus la rédaction ni la relecture.

Simulation et import refont la fusion des fichiers du dépôt : le fichier de travail n'est jamais gardé. La requête vérifie et réserve, puis un worker de la file `async_heavy` fusionne et lance l'import (`Deposit\Run\RunDepositImport`) ; la page du dépôt suit la préparation et dit pourquoi elle a échoué. Tant qu'elle attend ou tourne, les fichiers du dépôt ne changent pas. Une préparation que personne n'a prise se redonne à un worker ou s'annule depuis la page ; une préparation sans signe de vie depuis 10 minutes se relance. Si c'est le job de CsvImporter qui reste en attente, lancer `php bin/console csvimporter:run-job <id>`. Une fois la simulation terminée, la page liste ce que l'import créera dans la boutique (100 lignes au plus, avec le total). Dans une boutique sans file, la fusion se fait dans la requête (voir les limites).

### Relecture et mise en ligne

- Les fiches importées sont `imported` ; celles que l'assistant ne peut pas garantir sont `to_review`, avec le champ et le motif. Les onglets par gabarit comptent les fiches `imported`, `to_review` et `validated`.
- Valider : cocher des fiches, ou « tout valider » sur l'onglet et le filtre courants. « Tout valider » ne prend que les fiches `imported` : celles à vérifier restent à vérifier tant qu'elles ne sont pas cochées une à une.
- Mettre en ligne : par gabarit ou pour tous. Seules les fiches `validated` passent en ligne. Le produit devient visible, jamais masqué : un produit déjà visible est compté à part, et sa fiche passe `online` quand même. La mise en ligne se fait par tranches de 200 fiches, chacune en une transaction, et purge le cache partagé des produits rendus visibles. Une ligne du journal d'administration dit combien de fiches sont passées en ligne.
- Événement `CatalogAssistant\Event\SheetsPublishedEvent` (`productIds`, `supplierModelId`) : il part après chaque tranche validée en base, avec les seuls produits devenus visibles. Un module d'indexation, de flux ou de plan de site s'y abonne, car la visibilité est posée par une mise à jour directe, sans passer par l'événement de bascule du cœur.
- Corrections en place : catégorie, marque, gabarit, valeur d'une caractéristique, fiche par fiche. Elles passent par les services du cœur. Le motif du champ corrigé disparaît de la fiche. Elles sont protégées au réimport, comme toute retouche manuelle (voir « Corrections manuelles respectées »).
- Changer le gabarit d'un produit supprime, côté cœur, ses valeurs de caractéristiques que le nouveau gabarit n'a pas, et ses déclinaisons qui portent un attribut que le nouveau gabarit n'a pas. Quand l'impact n'est pas nul, l'écran le chiffre (valeurs et déclinaisons) sur une page de confirmation, sans rien écrire. L'impact est recalculé à la confirmation ; s'il a changé, rien n'est écrit.
- Une caractéristique qui porte plusieurs valeurs sur un produit ne se corrige pas en place : le champ est désactivé, la correction se fait sur la fiche du produit. Pour la catégorie, la liste de choix est proposée jusqu'à 2 000 catégories ; au-delà, la saisie se fait par identifiant.

### Supprimer un modèle

La suppression est dans la liste des modèles, avec confirmation. Elle part avec le modèle : ses séries de questions, ses marques « à vérifier », ses exécutions de rédaction et leurs coûts, ses fiches de rédaction, ses propositions de référentiel, et le profil CsvImporter qui lui était lié. Les jobs CsvImporter passés avec ce profil restent, sans profil.

Restent : les produits, l'état des fiches (la fiche garde son état, sans modèle), les empreintes des corrections manuelles, les jobs CsvImporter, et les dépôts (sans modèle, jusqu'à leur purge) avec leurs analyses. Le profil supprimé, un import lancé depuis CsvImporter ne protège plus les corrections manuelles : c'est la raison de sa suppression avec le modèle.

La suppression est refusée tant que quelque chose travaille pour le modèle : une analyse, une préparation du référentiel ou une rédaction en attente ou en cours avec un worker vivant, un import d'un de ses dépôts, ou un job CsvImporter de son profil, en attente ou en cours. Une exécution marquée « en cours » dont le worker ne bat plus depuis 25 minutes ne bloque pas.

## Modèle fournisseur

Un modèle décrit un fournisseur : comment reconnaître ses fichiers, comment les assembler, avec quel profil CsvImporter les importer. Il se lit et s'écrit en JSON ; l'exemple complet est `Resources/example/supplier-model.json`. Il se charge avec `Supplier\SupplierModelDefinition::fromArray()` et se garde avec `Supplier\SupplierModelRepository::save()` (un nom de modèle est unique, 100 caractères au plus).

Les clés :

- `name` et `version` : le nom du modèle, et son numéro de version (1 au moins).
- `recognition.headers` : les en-têtes du fichier principal, qui servent à reconnaître un dépôt. Ils sont mis en forme avant comparaison : minuscules, sans accent, toute suite de caractères qui ne sont ni lettres ni chiffres devient un `_`.
- `joinKey` : le nom de la colonne qui porte la clé d'article dans le fichier de travail. Les fichiers se rejoignent par elle.
- `decimalSeparator` : `.` ou `,` (ou `null`). C'est le séparateur des nombres du fournisseur, utilisé pour lire les fichiers et par le profil d'import.
- `files` : la liste des fichiers du dépôt. Le premier est le fichier principal. Chacun a :
  - `role` : une étiquette libre (`price`, `features`…) ;
  - `pattern` : un motif de nom de fichier avec jokers (`acme_tarif_*.xlsx`), sans tenir compte de la casse ; `null` accepte tous les fichiers du dépôt ; plusieurs motifs se séparent par `/` quand la définition vaut pour un groupe de fichiers ;
  - `sheet` : la feuille d'un classeur, `null` pour la première ;
  - `layout` : `wide` (une ligne par article, une colonne par donnée) ou `long` (une ligne par article et par donnée, un nom et une valeur) ;
  - `key` : l'en-tête de la colonne qui porte la clé d'article dans ce fichier ;
  - pour un fichier `long` : `nameColumn`, `valueColumn`, et `keep`, la liste des noms à garder (sans `keep`, tous les noms le sont).
- `certaintyThreshold` : le seuil de certitude, entre 0 (exclu) et 1, 0,8 par défaut. Une proposition de l'IA au moins aussi sûre que le seuil peut être acceptée en bloc ; en dessous, elle reste une question ou met la fiche « à vérifier ».
- `defaultCategory` : le chemin de la catégorie par défaut (`Casques > Jet`, séparateur `>`), ou `null`. Elle sert aux produits dont aucune famille ni référence ne dit la catégorie.
- `categoryExclusions` : les noms de catégories de la boutique que l'assistant ne propose jamais (`Promotions`, `Marques`…). Vide par défaut. Se règle sur l'écran de réglages du modèle.
- `writing` : la rédaction des fiches.
  - `mode` : `rewrite` (l'IA rédige à partir des données du fichier, défaut), `translate` (l'IA traduit les textes du fichier vers la langue par défaut de la boutique) ou `verbatim` (les textes du fichier sont écrits tels quels, après nettoyage, sans IA) ;
  - `examples` : trois exemples de description au plus, pour donner le style.
- `dictionaries` : des tables de correspondance, conservées avec le modèle.
  - `families` : famille du fichier vers chemin de catégorie ; `attributeValues` : valeur du fichier vers valeur d'attribut de la boutique, par attribut. L'analyse les remplit et en tire des règles `map` du profil. `units` est gardé tel quel : aucune étape ne l'applique.
  - `references` : référence d'un produit parent vers chemin de catégorie, pour un fichier sans colonne famille. Elle sert à ne plus redemander la catégorie, et est appliquée à l'import quand le profil peut lire la référence parent (voir les limites).
  - `features` : une entrée par caractéristique du fournisseur, clé exacte du nom. `keep` (la garder), `featureId` (celle de la boutique, `null` tant que rien n'est créé), `names` (nom par langue, `xx_XX`), `separator` (séparateur de valeurs multiples, ou `null`), `values` (valeur source vers valeur par langue), `templateIds` (gabarits où la rattacher) et `origin` : `ai`, `mapping` (table du marchand) ou `merchant`.
- `instruction` : le guide de rédaction du marchand, lu par la rédaction. Vide, le module suit une consigne professionnelle par défaut. Se règle sur l'écran de réglages du modèle, comme `writing`.
- `profile` : le profil CsvImporter version 2 (colonnes, règles, regroupement, déclinaison par défaut), écrit dans le modèle. Le module ne le déduit pas : il le contrôle et l'envoie à CsvImporter. Son format est décrit dans le README de CsvImporter. Il lit le fichier de travail, qui est un texte sans feuille ; ses colonnes portent les noms de colonnes de la fusion.

Un modèle écrit avant ces clés se relit : les valeurs par défaut s'appliquent. Extrait de l'exemple :

```json
"certaintyThreshold": 0.8,
"defaultCategory": "Équipement",
"categoryExclusions": ["Promotions", "Nouveautés", "Marques"],
"writing": {
    "mode": "rewrite",
    "examples": ["<p>Casque jet en ABS, calotte compacte et écran long. Livré avec une visière amovible.</p>"]
},
"dictionaries": {
    "references": {"CA-200": "Casques > Modulables"},
    "features": {
        "Color": {
            "keep": true,
            "featureId": null,
            "names": {"fr_FR": "Couleur", "de_DE": "Farbe"},
            "separator": "|",
            "values": {"Black": {"fr_FR": "Noir", "de_DE": "Schwarz"}},
            "templateIds": [],
            "origin": "mapping"
        }
    }
}
```

Pour changer une partie d'un modèle, `SupplierModelDefinition::withChanges(array $data)` remplace les clés de premier niveau données (pour un dictionnaire, passer `dictionaries` en entier) ; `SupplierModelRepository::save()` l'enregistre.

## Reconnaissance des fichiers

`Recognition\SupplierRecognizer::recognize()` reçoit les modèles et les fichiers d'un dépôt (`Recognition\DepositFile` : le nom du fichier et ses en-têtes), et répond par un statut.

- Un modèle n'est considéré que si chacun de ses motifs de nom correspond à au moins un fichier du dépôt.
- Le score est la ressemblance entre les en-têtes du modèle et ceux d'un fichier, comme des ensembles (taille de l'intersection divisée par celle de l'union), le meilleur fichier comptant. Une colonne ajoutée ou retirée par le fournisseur fait baisser le score sans faire perdre le modèle.
- Un modèle sans en-têtes mais avec des motifs vaut 1 quand tous les motifs correspondent.
- Seuil par défaut : 0,8 (modifiable en troisième argument). Sous le seuil, le statut est `unknown`.
- Si les deux meilleurs scores diffèrent de moins de 0,05, le statut est `ambiguous` et les deux candidats sont rendus : c'est au marchand de choisir. Sinon, `recognized`.
- Un modèle dont l'en-tête tient sur deux lignes est reconnu dès la page du dépôt, pour un CSV comme pour un classeur sans cellules fusionnées : le dépôt garde la lecture des deux lignes en plus de la première.
- Fichier principal qui est un groupe de fichiers : sa définition porte `seenColumns`, les colonnes vues dans l'un ou l'autre de ces fichiers (clé facultative, absente = un seul fichier), et `recognition.headers` les colonnes communes à tous. Chaque fichier du dépôt pris par le motif reçoit la plus faible de deux parts : celle des colonnes communes qu'il porte, celle de ses propres colonnes présentes dans `seenColumns`. Le score du modèle est la moyenne de ces notes, avec le même seuil (0,8). Une famille qui perd une colonne commune ou en apporte de nouvelles ne fait donc pas échouer le dépôt, et un fichier d'un autre fournisseur qui porte les colonnes communes parmi beaucoup d'autres n'est pas reconnu. Une série de questions encore ouverte est retrouvée par la même règle.

## Fusion et format long

`Merge\WorkFileBuilder::build($model, $paths, $filters)` lit les fichiers du dépôt et écrit le fichier de travail. Pour chaque fichier du modèle, tous les fichiers du dépôt dont le nom correspond au motif sont fusionnés ; un motif sans fichier refuse le dépôt. Un fichier du dépôt qui ne correspond à aucun motif est laissé de côté : la page du dépôt le nomme (20 noms au plus, avec le total).

- En-tête sur deux lignes : un fichier peut porter une ligne de groupes (cellules fusionnées, ou laissées vides à droite d'un titre) au-dessus de la ligne des colonnes. La définition de fichier porte alors `"headerLines": 2` (1 par défaut, clé absente = 1). Le nom d'une colonne est le groupe, un espace, puis le titre : `Dimensions` au-dessus de `Longueur` donne `Dimensions Longueur`. Le groupe se reporte à droite tant que la cellule de la ligne 1 est vide, une partie vide est omise (`REF` seul), et deux colonnes de même nom font refuser le fichier. Reconnaissance, fusion, référentiel de caractéristiques et analyse voient ces noms. La valeur vaut pour tous les fichiers du motif de la définition : un motif qui couvre des fichiers à une et à deux lignes d'en-tête se scinde en deux définitions. À l'analyse d'un fournisseur inconnu, l'IA propose `headerLines` 2 quand les deux premières lignes forment un en-tête ; un classeur à groupes fusionnés est accepté au dépôt.
- En largeur, la colonne clé est renommée du nom de `joinKey` et chaque autre colonne devient une colonne du fichier de travail. Une cellule vide n'est pas écrite. Dans un même fichier, si un article revient, la première ligne gagne (règle unique de la fusion, voir ci-dessous).
- Une colonne que plusieurs fichiers donnent : la cellule d'un article est celle du premier fichier du modèle qui a une valeur pour lui (le fichier principal, premier de `files`, puis les autres dans l'ordre du modèle ; l'ordre des chemins déposés ne compte pas). Une seule règle, pour tous les fichiers en largeur, ceux d'une même définition compris (plusieurs tarifs ou classeurs pour un motif, pris dans l'ordre des chemins déposés) : le premier fichier qui a une valeur pour une cellule la garde, et les suivants n'écrivent leurs cellules que là où elle est encore vide (insertion sans écrasement). `ProductGroup = 0100-HELMET` du tarif reste, `HELMET` du classeur ne le remplace pas, mais un article que le tarif ne connaît pas prend `HELMET` ; `Price = 10` de `tarif_1` reste, `Price = 12` de `tarif_2` est écarté et compté. Un article qui revient dans un même fichier garde sa première ligne, sans collision (deux lignes d'un fichier ne sont pas deux fichiers).
- Un nom retenu d'un fichier en format long qui est aussi le nom d'une colonne d'un fichier en largeur, ou de la clé, devient la colonne `<nom> (feature)` (suffixe répété si ce nom existe aussi) : `Length = 150.000` du tarif et `Length = 38,1 cm` de la spécification donnent `Length` et `Length (feature)`. La liste `keep` se lit sur le nom tel que le fichier le donne. Les colonnes de tous les fichiers en largeur sont lues avant la fusion (en-têtes seuls) dès qu'un fichier en long est présent.
- Le rapport donne les collisions par colonne et par fichier dont la valeur est restée (`MergeReport::collisions()`) : le nom de ce fichier, les noms des fichiers dont la valeur a été écartée et le nombre de cellules écartées parce que les deux valeurs existaient et différaient (deux valeurs égales ne comptent pas ; le fichier nommé est celui qui a écrit la cellule gardée, pas le propriétaire de la colonne), les fichiers en long et le nombre de valeurs écrites dans la colonne `(feature)`. Une colonne sans cellule concernée n'est pas comptée. `Merge\CollisionStore` les garde dans le dossier du dépôt du magasin (`collisions.json`, 0600, retiré avec le dépôt, copie temporaire laissée par un processus tué comprise ; jamais à côté d'un fichier rangé ailleurs) avec la signature des fichiers et du modèle ; `DepositImport` les écrit à chaque simulation ou import, la page du dépôt affiche une ligne d'avertissement par colonne (`merge_collisions` du présentateur) tant que la signature est celle de la fusion.
- Une référence qui revient dans un même fichier en largeur : les valeurs de sa première ligne sont gardées, une ligne suivante ne remplit qu'une cellule laissée vide. Le rapport compte, par fichier, les lignes qui répètent une référence lue plus haut, avec jusqu'à cinq références en exemple (`MergeReport::repeatedReferences()`). L'écran du dépôt les liste après la simulation, à côté des collisions de colonnes, et l'information est gardée avec elles dans le dossier du dépôt. Un fichier en format long, ou deux fichiers qui donnent la même référence, ne sont pas concernés.
- Une ligne de libellés sous les en-têtes (« (code article) ») n'est pas une donnée : sous un en-tête d'une ligne, la première ligne lue est écartée quand toutes ses cellules remplies sont entre parenthèses et qu'aucune ne porte de chiffre. La page du dépôt l'annonce (fichier, numéro de ligne, clé).
- En format long, chaque nom retenu devient une colonne. Plusieurs valeurs pour un même article et un même nom se joignent par `|`, sans doublon, dans l'ordre du fichier : c'est le format d'une caractéristique à plusieurs valeurs de CsvImporter.
- `$filters` est une table de fonctions par `role` de fichier. Une fonction reçoit les cellules d'une ligne lue et rend `false` pour l'écarter.
- Une ligne sans clé est écartée et comptée. Une ligne illisible est comptée et signalée (les vingt premiers problèmes sont gardés).
- Une clé compare octet pour octet : `DS393701` et `ds393701` sont deux articles. Une clé ou un nom de colonne de plus de 255 octets refuse le dépôt.
- Un article qui n'a aucune valeur dans la colonne `joinKey`, c'est-à-dire qu'aucun fichier en largeur ne connaît, n'est pas écrit ; le nombre en est rendu (`articlesWithoutKey`).
- Quand le regroupement du profil se fait par `keyColumns` (sans `parentColumn`), le fichier de travail gagne une colonne `Assistant parent reference`, qui porte la référence du produit parent calculée par le module. Ce nom est réservé : un fichier du dépôt qui l'a déjà refuse le dépôt.
- Le résultat est un objet `Merge\BuiltDeposit` : le chemin du fichier, un rapport (lignes lues, gardées, écartées, sans clé, illisibles, cellules écrites, colonnes) et le nombre d'articles.

Le fichier de travail est un CSV en UTF-8, séparé par `;`, avec une ligne par article classée par clé. Il est écrit dans `var/catalog-assistant/work/` (hors docroot, 0600). Une cellule qui commencerait par `=`, `+`, `-` ou `@` y est préfixée d'une apostrophe, que l'import retire. Les références restent du texte de bout en bout : `06015162` garde son zéro.

### Produits absents du dernier fichier

Après une simulation, la page du dépôt propose la case « Mettre hors ligne les produits absents de ces fichiers », décochée par défaut, avec leur nombre, le nombre de produits en ligne du fournisseur et les premières références. S'il n'y en a aucun, il n'y a pas de case. Le choix et le nombre affiché sont attachés au job de l'import demandé : une demande suivante, même annulée ou refusée, ne change pas ce qu'un job déjà créé doit faire. Une fois l'import réussi, les produits concernés passent hors ligne et leur fiche passe `withdrawn`. Une simulation, un import échoué ou une case non cochée ne changent rien. Un import traité une seconde fois non plus.

Un produit est « du fournisseur » quand c'est un import de son modèle qui l'a **créé**. Cette origine est écrite à la création et n'est jamais remplacée. Un produit créé à la main ou par un autre fournisseur, puis mis à jour par ce fichier ou marqué « à vérifier », n'est ni mis hors ligne, ni compté, ni listé, ni supprimable ici. Un modèle supprimé emporte l'origine : ses produits ne sont plus jamais touchés. Les fiches enregistrées avant que l'origine soit mémorisée ont une origine inconnue et ne sont jamais mises hors ligne ; la page du dépôt dit combien d'entre elles sont absentes des fichiers.

Un produit du fournisseur est « absent » quand ni sa référence ni celle d'aucune de ses déclinaisons n'est dans les fichiers. Le doute garde le produit en ligne :

- une ligne refusée, écartée par un filtre ou inchangée compte comme présente ; les références sont lues dans les fichiers déposés et dans le fichier fusionné, telles qu'elles sont écrites puis après les règles du profil ;
- tous les onglets d'un classeur sont lus, et toutes les cellules d'un fichier qu'aucune description du modèle ne nomme ;
- si une ligne d'un fichier est illisible (nombre de colonnes, encodage, cellule en erreur), la case n'est pas proposée et la page dit combien de lignes le sont.

Une ligne lisible sans référence ne nomme aucun produit : la case reste proposée et la page dit à côté combien de lignes n'en ont pas, parmi les fichiers que le modèle décrit.

L'import est refusé, avec le message « simulez à nouveau », quand un import réel du même fournisseur a été demandé depuis la simulation (les imports échoués de ce dépôt, que l'on relance, ne comptent pas), ou, case cochée, quand les produits absents sont plus nombreux que le nombre affiché (le formulaire l'envoie ; absent ou illisible, l'import est refusé aussi).

Le nombre affiché est un maximum jusqu'au bout. Au début de la suite de l'import, si les produits absents en ligne sont plus nombreux, aucun n'est mis hors ligne et la page du dépôt le dit : déposer de nouveau les fichiers, simuler, puis importer en cochant la case. Une reprise après une coupure déduit ce qui est déjà fait, et la page affiche le total.

La suite d'un import n'est exécutée (file, commande ou bouton) que dans les 24 heures qui suivent la fin de son job (`AbsenceApplier::FOLLOW_UP_LIFETIME_SECONDS`) : un import plus récent fait dans CsvImporter avec un autre profil n'est pas vu. Passé ce délai, ou quand la fin du job n'est pas enregistrée, rien n'est mis hors ligne ni ramené à la relecture, et la page du dépôt le dit.

L'écran « Produits retirés » d'un modèle (liste des modèles et page du dépôt, `/admin/catalog-assistant/model/{id}/withdrawn`) les liste par pages de 50, avec référence, titre et date du retrait. « Remettre en ligne » rend au produit sa visibilité et sa fiche son état d'avant. « Supprimer » mène à une page de confirmation qui dit combien de produits seront supprimés, définitivement, par l'événement de suppression du cœur ; chaque produit est revérifié (encore retiré, hors ligne, de ce modèle), sinon il est gardé et signalé. On ne supprime que les produits cochés de la page affichée.

Une fiche `withdrawn` n'est ni rédigée ni mise en ligne, et elle est comptée à part. Quand son produit revient dans un fichier importé, case cochée ou non, elle quitte la liste, reste hors ligne et passe `to_review` avec le motif : il n'est jamais remis en ligne tout seul. Un produit retiré remis en ligne à la main retrouve son état au prochain import qui le contient.

Ce traitement suit l'import : par un second consommateur du message de CsvImporter dans une boutique avec file, à la fin de la commande `csvimporter:run-job` sans file, et seulement si elle réussit. Quand l'import s'arrête sur une erreur, ce second consommateur échoue aussi, pour que la nouvelle tentative de la file l'exécute ; il ne demande pas lui-même de tentative. Les traitements de deux imports d'un même fournisseur ne tournent jamais en même temps.

**Rien n'est fait dès qu'un import réel plus récent du même fournisseur a été demandé** (terminé, en attente ou échoué) : les références lues sont celles d'un fichier plus ancien. La règle vaut aussi pour un traitement rejoué tard, et pour une mise hors ligne en cours, qui s'arrête avant la tranche de produits suivante.

Si le traitement n'a pas eu lieu, la page du dépôt le dit, case cochée ou non, et le journal de la boutique en donne la raison en cas d'échec. Case cochée, le bouton « Relancer la mise hors ligne » (même droit que la case) le rejoue. Case non cochée, « Relancer la suite de l'import » (droit de modification du module) repasse seulement à vérifier les produits retirés revenus dans les fichiers : rien n'est mis hors ligne. La relance ne fait rien quand le traitement a déjà réussi.

## Lancer l'import

`Import\ImportLauncher::launch($model, $workFilePath, $dryRun, $adminId, $workColumns)` fait importer le fichier de travail par CsvImporter.

1. Il construit le profil à partir du modèle, et le contrôle : il refuse un profil que CsvImporter refuserait, un profil qui nomme une colonne absente du fichier de travail (quand `$workColumns` est donné, avec les colonnes du rapport de fusion), ou des règles qui échouent sur les vingt premières lignes. Dans ces cas, aucun profil ni job n'est créé et le fichier de travail reste en place.
2. Il enregistre le profil sous le nom `Catalog assistant: <nom du modèle>` (séparateur `;`, UTF-8, séparateur décimal du modèle) et lie le modèle à ce profil. Aux lancements suivants, le même profil est mis à jour. S'il a été supprimé, un nouveau est créé sous un nom libre.
3. Il dépose le fichier de travail par `UploadStore::stageFromPath()` de CsvImporter (plafond de 512 Mo), crée le job en mode `create_or_update`, simulation ou non, puis le confie à la file de CsvImporter. Le fichier de travail est alors supprimé, le job ayant sa propre copie.
4. Il rend le job et `started`. Si la file n'a pas pu prendre le job, `started` est faux et le job reste en attente.

Un import lancé à la main depuis CsvImporter avec un profil qui n'est lié à aucun modèle n'intéresse pas ce module : ni garde des corrections, ni état de fiche, ni événement.

## Analyse d'un fichier inconnu et questions

Quand un fournisseur n'a pas de modèle, l'IA lit un échantillon de ses fichiers et en propose un. Quand elle n'est pas sûre, elle pose une question au marchand au lieu de trancher.

`Analysis\DepositAnalyzer::analyse(string $modelName, array $files, string $locale, array $exclusions = [], ?string $reasonLocale = null): AnalysisOutcome` : `$files` est une liste de `Analysis\DepositInput(string $path, string $name)` (pour un fournisseur inconnu, au-delà de 8 fichiers, ceux de même nature forment un groupe décrit par un seul échantillon ; au-delà de 8 groupes, les plus proches qui ont la même hauteur d'en-tête et une colonne de référence commune sont réunis, et le dépôt n'est refusé que si aucune réunion n'est permise : voir `Analysis\FileGrouping`), `$locale` la langue dans laquelle la boutique est lue (catégories, attributs), `$reasonLocale` la langue des motifs que l'IA écrit (celle de la boutique si elle est omise ; l'écran du dépôt donne la langue du back-office du marchand qui lance l'analyse, gardée dans la colonne `locale` de l'exécution), `$exclusions` des noms de catégories à ne jamais proposer pour un fournisseur inconnu. L'écran du dépôt les fournit : le marchand les coche avant de lancer l'analyse (une case est un nom de catégorie de la boutique : il écarte toutes les catégories de ce nom et ce qui est dessous, et les catégories de même nom ne forment qu'une case, qui dit combien elle en couvre ; au plus 100 noms, au-delà le formulaire est refusé avec un message, sans rien couper). Elles sont gardées sur le dépôt (colonne `category_exclusions`, posée dans la transaction qui crée l'exécution, donc un lancement refusé ne change rien), lues par le worker, et reprises par le modèle que l'analyse crée. Un formulaire qui ne porte pas le champ laisse ce que le dépôt garde ; le dépôt d'un fournisseur connu ne prend rien, le modèle garde les siennes. Il reconnaît d'abord le dépôt, puis :

- plusieurs modèles se valent (statut `ambiguous`) : il rend les deux candidats, sans appel à l'IA ;
- un modèle est reconnu (`recognized`) : il ne cherche que les valeurs nouvelles du dépôt ;
- aucun modèle (`analysed`) : l'IA lit le dépôt, puis les familles et les valeurs d'attribut nouvelles sont rapprochées de la boutique. Un fournisseur inconnu coûte donc deux appels ou plus.

`resolveNewValues(int $modelId, array $files, string $locale, ?string $reasonLocale = null): AnalysisOutcome` fait la seconde étape seule pour un modèle choisi par le marchand. Le résultat, `Analysis\AnalysisOutcome`, porte le statut, le modèle, l'identifiant de la série de questions (`seriesId`), les candidats, le coût, le nombre de requêtes, le nombre de propositions appliquées sans question (`appliedWithoutQuestion` : celles restées sans place parmi les 20, qui ne créent jamais rien, et les valeurs que l'IA a rapprochées avec assez de certitude, qui ne donnent pas de question) et ce qui est reporté au dépôt suivant (`deferredReferences`, `deferredValues`).

Ce que l'IA propose, chaque fois avec une certitude et un motif : la cible de chaque colonne, des règles de transformation (essayées sur l'échantillon avant d'être retenues), le regroupement des lignes en produits (trois groupes d'exemple sont montrés), les lignes à écarter (un total en bas de fichier, une seconde ligne d'en-tête : détection par heuristique sur l'échantillon), la catégorie par défaut. Le profil final est généré par `ProfileGenerator` : une proposition qui le rendrait refusé par CsvImporter est renvoyée à l'IA avec la cause, sans texte du fichier.

Le poids se stocke en kilogrammes. Quand l'en-tête d'une colonne proposée comme poids donne une autre unité (« Poids (g) », « Poids (en g) », « g/pce », « lb », « oz »), la question de cette colonne le signale : répondre « poids » écrit la conversion vers le kilogramme (règle `unit` pour mg et g, `coefficient` pour lb et oz), répondre autre chose la retire. « Tout accepter » et « Terminer » suivent la même règle. Une colonne mise au poids à la main alors que l'IA proposait autre chose n'est pas convertie ; pour un modèle connu sans conversion, la page du dépôt nomme la colonne et l'unité lue avant la simulation.

Le prix d'achat ne devient jamais un prix de vente sans réponse. Quand une colonne proposée comme prix ou prix promotionnel dit être celle du fournisseur par son en-tête (un mot « achat », « PAHT », « PrixAchat », « P.A. », « purchase », « buy », « cost », « coût », « trade », « wholesale », « revendeur », « dealer », « fournisseur », « supplier », « prix pro » ou « net », en majuscules ou en minuscules, avec ou sans accent, mots collés en « CamelCase » compris), sa question le signale, sans appel d'IA. Un mot de prix de vente dans le même en-tête l'emporte : « Prix de vente net », « Prix public HT », « PVC », « Prix conseillé », « retail », « selling » ne sont jamais marqués. Le motif que l'IA donne de la colonne n'est pas lu : la consigne définit `price` comme le prix d'achat du fournisseur, et l'IA recopie cette définition sur toute colonne de prix. Trois réponses sont offertes : « Appliquer un coefficient » (un facteur de 1 à 10, et un arrondi facultatif comme `0.90` : la règle `coefficient` de CsvImporter est écrite sur la colonne, toujours après les règles qui nettoient la même colonne, quel que soit l'ordre des réponses), « Prix de vente tel quel » (aucune règle) et « Ne pas importer le prix » (la colonne est écartée). La question n'a pas de réponse proposée : « Tout accepter » la laisse ouverte quelle que soit la certitude, elle est toujours posée même quand la série est pleine, et « Terminer » est refusé tant qu'elle est ouverte, même avec la case qui prend les réponses proposées (`PurchasePriceUnanswered`). Quand l'IA propose elle-même un coefficient sur la colonne (règle `coefficient` dont la cible, ou à défaut la colonne, est la colonne lue comme prix), la question de la colonne reste une question ordinaire tant que ce coefficient tient : le marchand l'accepte avec lui. S'il refuse le coefficient, la question de la colonne se rouvre (même déjà répondue) et doit être répondue. À la clôture, le profil final est contrôlé : une colonne de prix qui ressemble à un prix d'achat sans coefficient ni réponse « tel quel » refuse la clôture (`PurchasePriceUnanswered`). Choisir une autre cible que le prix, ou changer la réponse plus tard, retire le coefficient que cette question avait écrit. La réponse d'une colonne de prix de ce type porte `{"field": "price", "price": "as-is"}` ou `{"field": "price", "price": "coefficient", "factor": "1.8", "ending": "0.90"}` ; un `field` de prix sans `price` est refusé (`InvalidAnswer`), sauf pour la colonne couverte par un coefficient de l'IA. Le modèle d'un fournisseur déjà enregistré n'est pas relu : la question ne vient que d'une analyse. Une colonne de prix de vente dont l'en-tête dit « net » ou « pro » pose la question à tort, et « Prix de vente tel quel » la clôt.

Une fiche déjà rédigée attend aussi quand une langue cochée n'a pas encore de titre pour son produit : une langue cochée après la rédaction ne redonne pas la fiche à rédiger, seulement à traduire (`waitingFor($modelId, $extraLocales)`, comptée par l'estimation). La langue des textes est nommée à l'IA par son nom (« French (fr_FR) »), tout le texte doit y être, valeurs du fichier comprises (coloris, matières). Aucun nombre, quantité ou caractéristique n'est ajouté s'il n'est pas donné comme tel par les données : un nombre dans une désignation est un code. Le poids est donné à l'IA sous le nom « Weight (kg) », toujours en kilogrammes, quel que soit l'en-tête de la colonne du fichier.

Quand l'IA est appelée, et quand elle ne l'est pas :

- Le contenu des fichiers (échantillon de 30 lignes : 10 au début, 10 réparties, 10 à la fin ; cellules coupées à 120 caractères ; 24 000 caractères par fichier) n'est transmis que comme donnée non fiable, jamais dans les consignes.
- Un dépôt dont le fournisseur est connu et qui n'apporte aucune valeur nouvelle (famille, valeur d'attribut, produit) ne fait aucun appel.
- Une valeur déjà dans les dictionnaires du modèle n'est jamais redemandée. Les valeurs nouvelles partent par lots de 100 valeurs ou 16 000 caractères.
- Les produits sans colonne famille sont rapprochés par leurs titres (50 par appel), seulement quand le profil peut lire la référence du produit parent.
- Une catégorie exclue du modèle est refusée, que l'IA la propose ou non.
- Si l'appel échoue (fournisseur, budget, plafond mensuel), `AiCallFailed` remonte et rien n'est écrit : ni série, ni modèle, ni dictionnaire.
- Une réponse de rapprochement refusée est redemandée une fois, erreurs comprises. Les réponses justes des deux essais sont gardées. Une valeur sans réponse juste n'est ni devinée ni appliquée : elle devient une question sans proposition, même au-delà des 20, et l'analyse aboutit avec son coût. Elle ne prend aucune des 20 places d'une série. Elle n'est renvoyée à l'IA, et facturée de nouveau, que lorsque le marchand lance lui-même une autre analyse (la page du dépôt le dit) ; une bonne réponse règle alors sa question ou lui donne une proposition. Jamais de relance automatique.
- Une réponse coupée à la limite de sortie n'est pas redemandée à l'identique : le lot est coupé en deux, deux fois au plus (100, 50, 25). Une réponse hors du format attendu est redemandée comme toute réponse refusée ; son coût est lu dans le journal d'usage de l'IA.
- Après deux lots de suite sans une seule réponse juste, plus rien n'est payé. Sans aucune réponse juste, l'analyse échoue, rien n'est écrit et elle peut être relancée. Sinon les réponses justes sont gardées et les autres valeurs, sans question, sont laissées en attente : le modèle les retient et l'import des fichiers qui les contiennent est refusé d'ici là (contrôle fait par le worker, message sur la page du dépôt). Deux issues : relancer l'analyse (facturée), ou « Répondre moi-même » sur la page du dépôt, qui en fait des questions sans aucun appel à l'IA (`SeriesService::answerMyself()`). Une analyse envoie 80 lots au plus, chacun deux fois au plus, soit 160 appels de rapprochement au plus.
- Une valeur n'attend que tant que sa colonne est lue comme à l'analyse (catégorie, cet attribut ; pour un produit, aucune colonne de catégorie) et qu'aucun dictionnaire ne la connaît (`SupplierModelDefinition::awaits()`). Une colonne corrigée retire ses valeurs des compteurs, et ses questions sans réponse de l'IA ne sont plus posées ni exigées ; elles reviennent si la colonne reprend son rôle.
- Aucun verrou n'est tenu pendant un appel à l'IA. Ce qu'elle a répondu est écrit sur le modèle et la série relus sous verrou : une réponse donnée ou une série terminée entre-temps par le marchand n'est pas écrasée, et une question nouvelle n'entre jamais dans une série terminée.
- Chaque réponse refusée est écrite au journal de la boutique (niveau warning) : usage, essai, ligne du journal d'usage de l'IA, erreurs (10 au plus, 300 caractères chacune). Jamais la réponse ni une donnée du fournisseur : pour l'analyse d'un fichier et le choix des caractéristiques, dont les erreurs peuvent en citer, seule la position de l'erreur est écrite.

Les questions. Une proposition devient une question quand elle crée quelque chose dans la boutique ou quand l'IA n'est pas assez sûre. Elles sont listées dans cet ordre : les colonnes, les règles, le regroupement et les lignes à écarter (un prix d'achat en tête), les valeurs auxquelles l'IA n'a pas répondu, les catégories et valeurs qui créent quelque chose, les catégories et valeurs peu sûres, puis le reste ; à l'intérieur, les propositions qui touchent le plus de lignes d'abord. Une série est relue dans cet ordre, quel que soit le moment où une question y a été ajoutée.

- Une catégorie ou une valeur d'attribut qui crée quelque chose, ou sous le seuil de certitude du modèle, est toujours demandée, quel qu'en soit le nombre, et n'est pas écrite dans le modèle avant la réponse. Un gros fichier peut donc en demander plusieurs centaines. Tant qu'une question de catégorie ou de valeur reste ouverte, l'import du fournisseur est refusé.
- Les autres propositions se partagent 20 places. Les colonnes, les règles, le regroupement et les lignes à écarter les prennent d'abord, puis les catégories et valeurs existantes dont l'IA est sûre. Sans place, la proposition est appliquée sans question, et la fiche concernée est marquée « à vérifier » quand elle est sous le seuil.
- Les valeurs auxquelles l'IA n'a pas répondu ne prennent aucune place.

Pour sortir vite d'une longue série, répondez d'abord aux colonnes (une colonne corrigée retire les questions de ses familles), au prix d'achat et aux valeurs sans réponse, placés en tête ; « Terminer » avec la case « Prendre la réponse proposée des questions restées ouvertes » accepte ensuite toutes les propositions restantes, et marque « à vérifier » les fiches de celles qui sont sous le seuil ou qui créent quelque chose. La case dit combien de catégories ou de valeurs peu sûres ou à créer seront ainsi acceptées. « Tout accepter au-dessus du seuil » enregistre toutes ses réponses en une fois, ou aucune. Après une simulation, la page du dépôt montre la liste complète de ce que l'import créera. Les analyses d'une version antérieure qui ont créé sans question gardent leur liste sur les pages du dépôt et de la série.

`Analysis\SeriesService` mène la série :

- `answer(int $questionId, array $answer): void` écrit la réponse dans le modèle. La forme dépend de la question : colonne `{"field": <champ ou "ignore">, "name": …, "locale": …}` (une colonne de prix qui ressemble à un prix d'achat demande aussi `price`, voir plus haut) ; règle, regroupement, ligne écartée `{"accept": true}` (sinon la proposition est laissée) ; catégorie par défaut `{"category": <chemin ou null>}` ; famille ou référence `{"category": <chemin>}` ; valeur d'attribut `{"value": …}`. Lève `InvalidAnswer` pour une réponse refusée.
- `acceptAllAboveThreshold(int $seriesId): int` prend la réponse proposée de toutes les questions dont la certitude atteint le seuil du modèle, sauf celle d'un prix d'achat, et rend leur nombre ;
- `finish(int $seriesId, bool $acceptUnanswered = false): SupplierModelDefinition` clôt la série et rend le modèle enregistré. Il lève `ValuesUnanswered` s'il reste une valeur à laquelle l'IA n'a pas répondu (l'import du fournisseur est alors refusé aussi, puisque le texte du fichier passerait pour une catégorie ou une valeur), `PurchasePriceUnanswered` s'il reste la question d'un prix d'achat, `$acceptUnanswered` ou non ; il lève `OpenQuestionsRemain` s'il reste des questions et que `$acceptUnanswered` est faux ; avec `true`, chaque question ouverte prend sa réponse proposée. Il lève `InvalidSupplierModel` si le modèle d'un fournisseur inconnu ne peut pas être importé tel quel, ou si son nom est pris.

`Analysis\SeriesRepository::find(int $id)` et `findQuestion(int $id)` relisent une série ou une question ; `Series::openQuestions()` liste les questions ouvertes ; `Question::$proposal` donne la phrase (`label()`), la réponse proposée, les autres choix, la certitude et le motif.

Les questions s'affichent comme une conversation. L'assistant ouvre par ce qu'il a lu et appliqué sans demander, puis pose une question à la fois, les colonnes et les règles d'abord. Chaque question montre sa certitude, le nombre de lignes touchées, le motif et un exemple tiré du fichier quand il y en a un. Une règle, un regroupement ou une ligne écartée s'écrivent en phrase dans la langue de l'écran, à partir de ce que la proposition porte (« Convertir les valeurs de la colonne « Poids (g) » des grammes en kilogrammes », « Remplacer 3 valeurs de la colonne « Color » : … »), jamais en description technique ; le motif est écrit par l'IA dans la langue du back-office du marchand qui a lancé l'analyse. Les réponses sont des boutons, la réponse proposée est marquée « proposé », et « Autre… » ouvre un champ libre adapté (colonne, catégorie, valeur) ; les champs catégorie et valeur suggèrent ce que la boutique contient et disent qu'un texte inconnu sera créé. Les questions répondues restent dans le fil avec la réponse donnée. Le panneau d'avancement reste en vue : progression, créations restantes, « Tout accepter au-dessus du seuil » et « Terminer et enregistrer le modèle ». Aucune de ces réponses n'appelle l'IA. Les champs de la fiche portent leur nom de l'écran de correspondance de l'import (Prix, Titre, Caractéristique « Matière »…), et l'état de la série s'affiche « Ouverte » ou « Terminée ».

Une réponse déjà donnée se change avec le lien « modifier » de sa bulle : la question se rouvre à sa place dans le fil, avec les mêmes boutons et le même champ « Autre… » (prérempli de la réponse donnée), et la nouvelle réponse remplace l'ancienne dans le modèle et dans le fil. C'est possible tant que la série est ouverte, pour les colonnes, les catégories (par défaut, famille, référence) et les valeurs d'attribut. Une règle, un regroupement ou une ligne écartée acceptés restent dans le modèle : leur réponse ne se modifie pas. Une réponse de colonne est refusée quand des valeurs (familles, valeurs d'attribut) ont déjà été réglées pour cette colonne et que la révision changerait ce qu'elle contient ; changer seulement la langue est accepté.

Ce qui est mémorisé :

- la série et ses questions (tables `catalog_assistant_analysis_series` et `catalog_assistant_analysis_question`). Pour un fournisseur inconnu, le modèle proposé reste dans la série et n'est enregistré, donc reconnu aux dépôts suivants, qu'à `finish` : un modèle à moitié confirmé ne doit pas être reconnu. Pour un modèle connu, chaque réponse est enregistrée aussitôt ;
- une série ouverte est reprise au dépôt suivant, sans nouvel appel : les questions déjà posées ne sont pas redemandées, les nouvelles s'ajoutent toutes à la série, quel qu'en soit le nombre (chacune crée quelque chose, est peu sûre ou n'a pas de réponse) ;
- les réponses dans les dictionnaires du modèle (`families`, `attributeValues`, `references`) et dans son profil, sous forme de règles `map` : le dépôt suivant du même fournisseur ne les redemande pas ;
- les marques « à vérifier » (table `catalog_assistant_review_mark`) : à l'import suivant, une ligne marquée met la fiche à l'état `to_review`, sauf si elle est déjà `validated` ou `online`. La marque s'appuie sur la valeur brute du fichier, copiée dans une colonne produite par une règle.

## Rédaction et traduction des fiches

Le module rédige les textes des fiches (titre, description courte, description, titre et description pour les moteurs de recherche) et les traduit dans les langues cochées. Cela se fait après l'import, en tâche de fond, jamais dans la transaction d'une ligne importée.

À chaque import d'un modèle, le module garde pour chaque produit ce que le fichier en dit : les colonnes que le profil associe à un champ du produit (hors référence, prix, prix promotionnel, stock, EAN et image, qui ne changent jamais un texte), les textes du fichier dans la langue par défaut, la colonne de catégorie produite par le module le cas échéant. Une colonne que le profil n'associe à rien (une date de mise à jour) ne change rien. Un produit créé par l'import attend ses textes ; un produit déjà existant que le module n'a jamais vu est pris tel quel, et seul un changement de ses données demande de nouveaux textes.

`Writing\WritingLauncher` :

- `estimate(int $supplierModelId, array $extraLocales = []): WritingEstimate` : nombre de fiches en attente, de langues (la langue par défaut comprise), d'appels, et coût (`null` quand il est inconnu : le module ne fait aucun appel pour l'estimer). Le coût vient de la moyenne des 10 derniers appels de même nature quand il y en a ; sinon il est estimé d'après la taille des données (échantillon de 30 fiches) et le prix du modèle de chaque usage, et `estimated` vaut alors `true` ;
- `launch(int $supplierModelId, array $extraLocales = [], ?int $adminId = null): WritingLaunch` crée l'exécution avec les fiches en attente qu'aucune autre exécution ne tient, et la met en file. `started` est faux si la file n'a pas pris le message : l'exécution reste en attente. Lève `WritingRefused` si le modèle n'existe pas ou si une langue n'est pas une langue active de la boutique autre que la langue par défaut ;
- `resume(int $runId): bool` remet en file une exécution en attente, en pause ou échouée (sinon `WritingRefused`) ; seules les fiches encore en attente repartent ;
- `progress(int $runId): ?WritingProgress` : état (`queued`, `running`, `paused`, `done`, `failed`), message, nombre de fiches écrites, à vérifier et en attente, coût cumulé.

Quand l'IA est appelée, et quand elle ne l'est pas :

- Mode `rewrite` : un appel par lot de 5 fiches. Une fiche sans donnée à partir de laquelle écrire va « à vérifier ». Le guide du marchand (`instruction`) et les exemples (`writing.examples`) donnent le style.
- Mode `translate` : un appel par lot de 5 fiches pour traduire les textes du fichier vers la langue par défaut. Une fiche dont le fichier ne donne aucun texte n'appelle rien.
- Mode `verbatim` : aucun appel. Les textes du fichier sont écrits après nettoyage.
- Chaque langue cochée : un appel de traduction par lot de rédaction (5 fiches), depuis le texte de la langue par défaut tel qu'il est en base à ce moment. Une fiche sans texte dans la langue par défaut n'est pas traduite.
- Les deux titres se correspondent. En mode `rewrite`, quand le titre de la langue par défaut a été écrit par le module (et que personne ne l'a corrigé depuis), la traduction écrit aussi le titre de la langue cochée, traduit de celui-là, et remplace un titre venu de l'import : fiche importée en français « Blouson X 72 poches », rédigée en anglais « X Jacket », traduite en français « Veste X ». Un titre saisi ou corrigé à la main depuis l'import n'est jamais remplacé, sans fiche « à vérifier ». Quand le titre de la langue par défaut est resté celui du fichier (modes `translate` et `verbatim`, ou titre refusé parce que corrigé à la main), le titre importé de la langue cochée reste. Les autres textes d'origine import déjà présents ne sont jamais remplacés par une traduction.
- Un texte vide s'entend sans son HTML : un texte qui ne contient plus rien une fois les balises retirées, les entités décodées (`&nbsp;` compris) et les blancs retirés (`<p></p>`, `<p>&nbsp;</p>`, `<br>`, ce que le formulaire produit de l'administration enregistre quand on ne saisit rien) est un texte absent. Il compte comme tel pour le choix des fiches à traduire (une langue qui n'a que cela attend sa traduction), pour l'estimation et pour le rédacteur, qui peut alors l'écrire sans le prendre pour une saisie à la main. Le filtre est en PHP (`Writing\HtmlText::isBlank`), sur les textes que la lecture par lots de 500 fiches d'un modèle rend déjà : le SQL ne sait pas retirer le HTML. Un texte qui garde un mot reste un texte présent, et un texte qui contient une image, une vidéo, un cadre, un son, un objet, un trait ou un tableau n'est jamais vide, même sans un mot (une description faite d'un guide des tailles en image n'est ni écrasée ni demandée). Un refus « modifié à la main » mémorisé par une exécution plus ancienne pour un champ que le module n'a jamais écrit (pas d'empreinte) n'est plus retenu : le champ vide est redemandé et écrit. Limite connue : un texte que le module a écrit puis que le marchand a vidé à la main (ou laissé à `<p></p>`) rend la fiche candidate ; la traduction est payée une fois, le rédacteur refuse (empreinte du module qui ne correspond plus, saisie à la main) et le refus est mémorisé, comme pour un texte vidé tout à fait. On ne l'écarte pas des candidates : cela demanderait de lire les empreintes dans le choix des fiches (une requête de plus par lot, fiches, langues et champs), pour un cas rare qui coûte un appel et dont le résultat est juste.
- Vocabulaire de la langue traduite : quand la fiche a déjà, dans la langue visée, un texte venu du fichier et que personne n'a changé depuis (titre, chapô, description), la traduction le reçoit comme document de référence (« vocabulary sheet <numéro> », sans HTML, 600 caractères au plus) pour garder les mêmes mots (« Blouson » plutôt que « Veste »). La consigne dit que ce document ne donne aucun fait et n'appelle aucune réponse ; un texte saisi ou corrigé à la main depuis l'import, ou écrit par le module, n'est pas envoyé. L'estimation sans historique compte ces textes (ceux que la langue tient déjà, 600 caractères au plus chacun, quel qu'en soit l'auteur : borne haute).
- Ce que la rédaction lit de la fiche : les valeurs d'un attribut (taille…) arrivent dans l'ordre naturel des tailles (XXS, XS, S, M, L, XL, 2XL ou XXL, 3XL… puis les nombres croissants ; une valeur inconnue garde l'ordre du fichier, après celles-là), triées par le code (`Writing\SizeOrder`) et non par la consigne. Les lignes de données portent le nom que le catalogue donne à la caractéristique ou à l'attribut (`Doublure`, `Taille`), pas l'en-tête du fichier (`Intérieur`, `Pointure ou taille`) ; c'est un simple affichage (`SheetSource::labelsOf`) : la source gardée par produit, et son empreinte, restent les cellules du fichier. La consigne dit que la marque n'ouvre le titre que si la fiche la donne (colonne associée à la marque, ou désignation) et qu'elle n'est jamais inventée, que le nom d'un attribut ou d'une caractéristique est celui de la ligne de la fiche, traduit mais jamais renommé, et que sa valeur est traduite fidèlement.
- Une traduction qui ne rend pas un texte qu'une langue n'a pas (le titre d'une langue par défaut qui n'en a pas, par exemple) ne fait pas repayer la fiche à chaque lancement : le champ laissé vide est mémorisé par fiche et par langue (`kept` de l'exécution, motif `left empty` lié à l'empreinte du texte de la langue par défaut dont la traduction est partie). La fiche n'est plus proposée pour ce seul champ, ni comptée par l'estimation, tant que ce texte de la langue par défaut ne change pas ; s'il change, elle l'est de nouveau. Ce n'est pas un motif de « à vérifier ». Le refus du rédacteur (texte corrigé à la main, produit sans catégorie, texte de recherche sans titre) est mémorisé de la même façon. La mémoire est celle de la dernière exécution qui a écrit la langue pour la fiche : une exécution qui a écrit la langue sans rien garder enregistre une liste vide, et ce qu'une exécution plus ancienne avait gardé n'est plus mémorisé. Un refus pour défaut de catégorie ou de titre n'est plus mémorisé dès que le produit a une catégorie, ou la langue un titre. Un texte vide que l'IA devrait rendre (la langue par défaut le contient) n'est jamais mémorisé : la réponse est refusée, redemandée, puis la fiche passe « à vérifier ».
- Limite : un titre venu de l'import n'est réaligné sur le titre écrit par le module que lorsque la traduction de la fiche est demandée, c'est-à-dire quand la langue manque d'un texte. Une langue cochée après la rédaction, dont le fichier fournit déjà tous les textes (titre, chapô, description, métas), garde son titre d'import ; la fiche n'est pas retraduite pour ce seul titre : une traduction qui ne le rendrait pas serait redemandée, et payée, à chaque lancement.
- Une fiche déjà à jour (texte écrit depuis les données actuelles) n'appelle rien : un second import identique, ou qui ne change que des champs sans effet sur les textes, ne coûte rien.
- Une réponse inutilisable (champ vide, titre SEO de plus de 65 caractères, description SEO de plus de 155, titre de plus de 255) est redemandée une fois. Si un lot de plusieurs fiches échoue encore, les fiches justes sont écrites et chaque fiche fausse est redemandée seule ; celle qui échoue encore passe « à vérifier » avec le motif.
- Tout appel, échoué compris, est enregistré dans la dépense de l'exécution.

Ce qui est mémorisé :

- par produit, ce que le fichier disait la dernière fois et ce à partir de quoi les textes ont été écrits (tables `catalog_assistant_writing_*`) ;
- par exécution, ses fiches, les langues déjà faites pour chacune, le motif des fiches à vérifier et le coût ;
- par texte écrit, une empreinte et son origine (voir plus bas).

Écriture et reprise :

- Les textes s'écrivent une langue à la fois, par les services du cœur, en une transaction avec leurs empreintes. La visibilité de la fiche n'est jamais touchée. Un produit sans catégorie par défaut garde ses titre et descriptions (motif `no category`) ; un produit sans titre dans la langue garde ses textes SEO (motif `no title`).
- Une exécution a un propriétaire, qui bat avant chaque appel. Un worker mort est remplacé : après 25 minutes sans battement, l'exécution est reprise par `resume` ou, pour ses fiches, par un nouveau `launch`. Le worker dépossédé s'arrête à son prochain battement sans plus écrire.
- Le coût passe par le budget de l'usage de rédaction ou de traduction : le budget épuisé met l'exécution en pause.

## Référentiel de caractéristiques

Un fichier fournisseur nomme ses caractéristiques à sa façon (`Color`, `Width Imperial`, `Width Metric`…). Le référentiel décide lesquelles garder, les rapproche de celles de la boutique, les crée si besoin, traduit leurs noms et leurs valeurs, et fait écrire l'import avec les noms de la boutique. Il se fait en deux temps : une proposition à relire, puis son application.

`FeatureReference\FeatureReferenceService` :

- `prepare(SupplierModelDefinition $model, array $paths, array $extraLocales = [], ?string $mappingTable = null): StoredFeatureProposal` lit les caractéristiques des fichiers (`$paths`), demande à l'IA ce que la boutique et le modèle n'ont pas encore, et enregistre une proposition `pending` (une nouvelle proposition remplace la précédente en attente). Le modèle doit être enregistré. Lève `AiCallFailed`, `InvalidMappingTable`, `InvalidFeatureProposal`, `InvalidSupplierModel` ;
- `apply(int $proposalId): SupplierModelDefinition` applique la proposition en une transaction et rend le modèle mis à jour.

Autour : `FeatureProposalRepository::pendingFor(int $supplierModelId): ?StoredFeatureProposal`, `find(int $id)`, `replace(int $id, FeatureProposal $proposal)` pour une correction du marchand, `discard(int $id)` ; `FeatureReferenceApplier::apply(int $proposalId): SupplierModelDefinition`.

Table de correspondance du marchand (CSV ou xlsx, `$mappingTable`), envoyée depuis le formulaire de préparation (champ facultatif, taille bornée comme la zone de dépôt, extensions `csv`, `tsv`, `txt`, `xlsx`). Le fichier est lu une fois à l'envoi : une table refusée (`InvalidMappingTable`) est dite au marchand dans la langue de l'interface, et rien n'est lancé ni gardé. Une table acceptée est rangée dans le dossier du dépôt (`mapping-table-<hasard>.csv` ou `.xlsx`, 0600), son chemin est porté par l'exécution (colonne `mapping_table`) jusqu'au worker, qui la passe à `prepare()` puis la supprime ; elle part aussi avec le dépôt à la purge. Une table disparue, ou hors des dossiers du module, termine l'exécution par un message. Format : colonne 1, le nom chez le fournisseur ; colonne 2, le nom dans la langue par défaut ; colonnes suivantes, une par langue (`fr_FR`, `de_DE`…). Les en-têtes sont obligatoires. Cette table l'emporte sur l'IA (`origin: mapping`) : la décision ne passe pas par l'IA, et le nom du fournisseur n'est pas envoyé. Les valeurs de ces caractéristiques, et leurs noms manquants dans une langue cochée, sont en revanche traduits par l'IA comme les autres.

Quand l'IA est appelée, et quand elle ne l'est pas :

- Deux temps : une décision par lot de 40 caractéristiques (garder ou écarter, rapprochement avec une caractéristique de la boutique, gabarits, certitude, motif), puis la traduction des noms et des valeurs par lots.
- Un nom qui ne diffère d'un autre que par une unité (`Width Metric`, `Width Imperial`) est regroupé : le groupe va dans un seul appel, et une seule caractéristique du groupe peut être gardée. La sœur d'une caractéristique déjà gardée est écartée sans appel.
- Une caractéristique déjà dans le dictionnaire du modèle n'est pas redécidée. Un second passage sans rien de nouveau ne fait aucun appel.
- Une langue cochée après coup : un appel qui ne porte que ce qui manque dans cette langue ; rien ne manque, aucun appel.
- Si l'appel échoue, rien n'est créé ni enregistré.

Application : la proposition est contrôlée en entier avant la première création. Une caractéristique de la boutique n'est jamais renommée (son titre est posé seulement s'il est vide dans la langue) ; une valeur existante est réutilisée, sans tenir compte de la casse ; les créations n'ajoutent pas la caractéristique à tous les gabarits, seulement à ceux de la proposition. Le modèle reçoit le dictionnaire `features`, la colonne du profil associée à la caractéristique de la boutique, une règle `map` qui traduit les valeurs, et la liste `keep` des fichiers en format long.

Ce qui est mémorisé : la proposition (table `catalog_assistant_feature_reference_proposal`) avec son statut `pending`, `applied` ou `discarded`, puis le dictionnaire `features` du modèle. Lancer `prepare` avant chaque import suit les valeurs nouvelles d'un dépôt.

## Corrections manuelles respectées

Après chaque ligne écrite, le module garde l'empreinte (SHA-256) de chaque valeur gardée qu'il vient d'écrire, par produit, champ, langue, et nom pour une caractéristique. Avant qu'un import suivant écrase l'un de ces champs, la valeur en base est comparée à son empreinte : si elle diffère, quelqu'un l'a corrigée depuis, et le champ est laissé tel quel. Le rapport porte alors l'avertissement que le champ a été conservé, avec le motif `manually edited`.

- Champs gardés : titre, description courte, description, les trois champs SEO, caractéristiques, catégorie, marque et gabarit.
- Suivent toujours le fichier : prix, prix promotionnel, stock, poids et EAN.
- Un champ que le module n'a jamais écrit n'a pas d'empreinte. Vide, l'import le remplit. Déjà rempli avec une autre valeur que celle du fichier, il est conservé, avec le motif `already filled in the shop` : c'est le cas d'une fiche créée à la main, ou d'un champ identique au fichier au premier import puis différent. Au premier import d'un fournisseur sur un catalogue existant, les titres et les catégories qui diffèrent du fichier sont donc conservés, avec un avertissement par champ.
- Chaque langue et chaque caractéristique ont leur empreinte : corriger une description en français ne protège pas celle en anglais.
- Les textes rédigés ou traduits par l'assistant gardent aussi leur empreinte, avec l'origine « rédigé par l'assistant ». Un import ne les réécrit pas avec le texte du fichier. Le champ est conservé sans avertissement par ligne : le rapport d'import porte une seule ligne de synthèse par motif (`%count champs ont été conservés : rédigé par l'assistant`). Une correction manuelle, elle, reste signalée ligne par ligne (`manually edited`).
- Si le texte du fichier (langue par défaut) change, la fiche repart en attente de rédaction, même quand le champ n'a pas été réécrit : au prochain lancement, les textes sont rédigés de nouveau depuis le nouveau fichier. Un texte corrigé à la main reste exclu de cette réécriture : les autres champs de la fiche sont réécrits, pas celui-là.
- La rédaction suit la même règle que l'import. Un champ qu'elle a écrit et qu'on a corrigé depuis n'est pas écrasé. Un champ qu'elle n'a jamais écrit n'est écrasé que s'il est vide ou égal au texte du fichier : sinon il peut être de la main d'un humain.
- Un titre venu de l'import est remplacé par la traduction du titre que le module a écrit dans la langue par défaut, jamais s'il a été corrigé à la main depuis (voir « Rédaction et traduction des fiches »).
- La traduction suit le texte de la langue par défaut. Quand une langue est cochée pour la traduction, le texte du fichier dans cette langue n'est plus lu pour la fiche : seule la langue par défaut commande. Exemple : le fichier a une colonne de titre allemand, le marchand coche l'allemand, l'assistant traduit depuis le français ; si le fournisseur ne change plus tard que le titre allemand, la ligne ne change rien d'autre pour l'import, et rien n'est retraduit. Dès que le texte en langue par défaut change, la fiche repart et la traduction est refaite.
- La simulation refuse exactement comme l'import réel, sans rien écrire.
- Les empreintes disparaissent avec le produit.

## État des fiches

L'état de chaque fiche vit dans la table `catalog_assistant_sheet_state` du module, jamais dans une catégorie de la boutique. Les états prévus sont `imported`, `to_review`, `validated`, `online` et `withdrawn` (voir « Produits absents du dernier fichier »), avec la liste des champs à revoir et le modèle d'origine.

Fonctionnement :

- `imported` est posé quand un import d'un modèle crée un produit. Ce produit est mis hors ligne en même temps. Une fiche déjà existante garde sa visibilité et son état ; une fiche déjà en ligne reste en ligne.
- `to_review` est posé, avec la liste des champs à revoir, par une marque « à vérifier » posée à l'analyse, et par la rédaction quand l'IA n'a pas su donner un texte utilisable pour la fiche. Une fiche `validated` ou `online` garde son état dans les deux cas ; pour la rédaction, le motif reste sur la fiche de l'exécution.
- `validated` est posé par la validation de l'écran de relecture, `online` par la mise en ligne (voir « Relecture et mise en ligne »). `Sheet\SheetStateRepository` permet aussi à un module de projet de les poser et de les relire.

## Événement pour un module de projet

`CatalogAssistant\Event\ProductSheetWrittenEvent` part pour chaque ligne d'un import de modèle qui a créé ou modifié un produit. C'est le point d'accroche pour ce que seul le projet sait faire : un code-barres tenu par un autre module, un contenu associé comme un guide des tailles, des accessoires.

- Contenu : `productId`, `productSaleElementsId`, `created` (vrai quand la ligne a créé le produit), `cells` (la ligne telle que l'import l'a lue, après les règles, par en-tête) et `supplierModelId`.
- Il part dans la transaction de la ligne, avant le commit, et avant que le module ne garde les empreintes, l'état de la fiche et la mise hors ligne. Un abonné qui lève une exception annule la ligne entière : ni empreinte, ni état, ni mise hors ligne, et la ligne est rapportée comme refusée avec le message. Ce que l'abonné écrit en base sur la connexion de Thelia est annulé avec elle ; ce qu'il envoie ailleurs ne l'est pas.
- Il ne part jamais en simulation, ni pour une ligne inchangée, écartée ou refusée.

```php
public static function getSubscribedEvents(): array
{
    return [ProductSheetWrittenEvent::class => 'onSheetWritten'];
}

public function onSheetWritten(ProductSheetWrittenEvent $event): void
{
    // compléter ce que seul le projet connaît : $event->productId, $event->cells['EAN']…
}
```

## Contrôle des fiches importées

`Tests/Playwright/sheet-check.spec.ts` prépare le contrôle humain d'un import, en lecture seule sur la boutique ; il est sauté sans `SHEET_CHECK_FILE`.

```bash
SHEET_CHECK_FILE=/chemin/fiches.json SHEET_CHECK_OUTPUT=/chemin/resultat npx playwright test sheet-check.spec.ts
```

L'entrée est une liste `{"supplier": …, "reference": …, "source": {colonne: valeur}, "expected": {"price": …, "reference": …, "category": …}}` (`category` facultative, `price` hors taxes). La sortie est une page `index.html` autonome : par fiche, la ligne du fichier à côté de la fiche créée et de ses captures, le verdict automatique sur la référence et le prix, les cases à cocher, les totaux par fournisseur et l'export CSV. Le parcours va au bout de la liste puis échoue en nommant les fiches absentes ou fausses. La langue lue est celle par défaut de la boutique (`SHEET_CHECK_LOCALE` pour une autre). La base de la boutique est lue (`MYSQL_COMMAND`, DDEV par défaut) pour les caractéristiques et certains noms de catégories.

## Volumétrie

Le module ne garde jamais un fichier entier en mémoire. Les fichiers du dépôt sont lus en flux. Leurs cellules passent par la table `catalog_assistant_work_row` (une ligne par cellule), insérées par paquets de 500, puis relues article par article et écrites dans le fichier de travail. La table est vidée par tranches de 5 000 à la fin, y compris quand la fusion échoue ; un processus tué en cours de route peut laisser les lignes de son lot, qu'aucun nettoyage de cette version ne retire.


## Limites connues

- Produits absents : un produit que deux fournisseurs vendent est rattaché à celui dont l'import l'a créé : absent du fichier de celui-là, il est mis hors ligne même si l'autre le propose encore.
- Catégories associées : l'IA peut proposer qu'un produit appartienne à d'autres catégories que la principale, quand elle en est sûre. Ces catégories sont gardées dans la proposition, mais ne sont pas écrites : CsvImporter ne pose qu'une catégorie par produit à l'import.
- Caractéristiques à valeurs multiples : la règle `map` traduit les cellules entières. Une combinaison de valeurs qu'aucun fichier déjà lu n'a montrée n'est pas traduite à l'import : elle est écrite telle que le fournisseur l'a écrite. Lancer `prepare` avant l'import ajoute les combinaisons du nouveau dépôt.
- Estimation du coût d'une rédaction qui n'a pas encore d'historique : calculée sur le prix du modèle affecté à l'usage, sans vérifier la connexion ni la devise. Elle est donnée comme estimée, avec des constantes qui n'ont pas été calées sur des mesures réelles. Dès que des appels ont eu lieu, la moyenne des 10 derniers la remplace.
- Catégories par référence : elles ne sont appliquées à l'import que si le profil peut lire la référence du produit parent. Quand une règle (hors filtre) réécrit une colonne qui sert au regroupement, le profil garde le regroupement de l'importeur et `dictionaries.references` n'est pas appliqué ; seule la catégorie par défaut l'est.
- Bornes des valeurs : l'analyse suit au plus 2 000 valeurs nouvelles par colonne et 2 000 références nouvelles par passage. Au-delà, les valeurs ne sont ni envoyées à l'IA ni retenues (`deferredValues`, `deferredReferences`), et une nouvelle analyse des mêmes fichiers ne les reprend pas forcément, la borne par colonne étant partagée entre valeurs connues et nouvelles. La page du dépôt affiche leur nombre. **L'import ne les bloque pas** : il les prend telles que le fichier les écrit (une famille ou une valeur d'attribut absente de la boutique est créée, une référence va dans la catégorie par défaut, s'il y en a une). Vérifiez la simulation, ou découpez les fichiers. Le référentiel de caractéristiques décide 600 caractéristiques au plus par passage, le reste attend le passage suivant, et traduit au plus 60 valeurs par caractéristique : au-delà, la caractéristique est traitée comme du texte libre.
- Les valeurs nouvelles ne sont lues que dans les fichiers en largeur, et seuls les attributs que la boutique a déjà sont contrôlés. Un fichier en format long, ou un attribut absent de la boutique, ne pose pas de question.
- À l'analyse, les règles proposées ne sont essayées que sur l'échantillon du fichier principal. Un total en bas de fichier ou une seconde ligne d'en-tête sont repérés par heuristique sur l'échantillon, et peuvent échapper à la détection.
- `dictionaries.units` est gardé avec le modèle mais aucune étape ne l'applique.
- Mode `translate` : la langue du fichier n'est pas portée par le modèle, l'IA la reconnaît d'elle-même.
- Un worker de rédaction lent, mais vivant, dont le battement dépasse 25 minutes peut être doublé par une reprise. Seul garde-fou : une fiche déjà à jour est close sans appel. Un worker dépossédé qui était entre son dernier battement et l'écriture des textes d'un lot peut encore écrire ce lot, déjà payé.
- Gabarit : il n'est protégé que si le produit n'en avait pas. CsvImporter ne pose le gabarit du fichier que sur un produit sans gabarit ; sur un produit qui en a un autre, il le garde et le dit en avertissement, sans passer par la garde du module.
- Classeur d'un nouveau fournisseur : il est refusé à l'envoi si une feuille quelconque, même annexe, contient une formule sans valeur calculée. Pour un fournisseur connu, seules les feuilles de son modèle sont lues.
- Durée de la fusion : environ 70 secondes et 80 Mo pour 127 000 références réparties sur 54 fichiers (jeu d'essai, poste de développement). Sans file Messenger, la fusion se fait dans la requête et le délai du serveur web ou du proxy peut fermer la page avant la fin.
- Groupes de fichiers : la colonne de référence se repère à son titre (`ref`, `reference`, `sku`, `code`, `referencia`, `riferimento`, `codigo`, `codice`). Avec un autre titre (« Article », « Modèle »), des fichiers à clés différentes peuvent être groupés, et l'analyse ne trouve alors pas de clé commune ; au-delà de 8 groupes, ces fichiers ne sont pas réunis et le dépôt est refusé avec un message.
- `seenColumns` est figé à l'analyse : beaucoup de familles nouvelles aux colonnes inédites font baisser le score, jusqu'à « fournisseur inconnu ». Un fichier étranger qui ne porte que des colonnes connues du groupe est reconnu.
- Analyse et préparation du référentiel : un battement est posé avant chaque appel à l'IA. Une tâche qui reste plus de 25 minutes sans appel (un seul appel très long, ou des fichiers très longs à lire entre deux appels) peut être reprise par un autre worker alors que le premier travaille encore. Les écritures du premier sont refusées ; la série de questions déjà créée est retrouvée à la reprise.
- Les motifs de refus d'un fichier illisible (`%reason%`) viennent de CsvImporter et restent en anglais dans l'interface française.
