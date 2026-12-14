# CatalogAssistant

Fiches produits depuis les fichiers d'un fournisseur. Le module range ces fichiers en une seule table de travail, la fait importer par CsvImporter, et respecte les corrections faites à la main sur les fiches.

Il s'appuie sur CsvImporter 2.1 ou plus : lecture des classeurs xlsx, déclinaisons, règles de transformation, événements d'écriture. Cette version est une alpha.

## Ce que cette version livre, et ce qui reste à venir

Livré :

- le modèle fournisseur et son dépôt en base ;
- la reconnaissance d'un dépôt de fichiers par ses en-têtes et ses noms ;
- la fusion de plusieurs fichiers, en largeur ou en format long, en un fichier de travail ;
- l'import de ce fichier par CsvImporter, en simulation ou pour de bon ;
- le respect des corrections manuelles, l'état des fiches créées et leur mise hors ligne ;
- l'événement `ProductSheetWrittenEvent`, pour un module de projet ;
- l'analyse d'un fichier inconnu par l'IA, qui propose un modèle fournisseur, et les questions posées au marchand quand elle n'est pas sûre ;
- la rédaction des textes des fiches et leur traduction dans les langues cochées, en tâche de fond, avec estimation du coût, pause et reprise ;
- le référentiel de caractéristiques : choix des caractéristiques utiles, rapprochement avec celles de la boutique, noms et valeurs traduits.

Reste à venir : les écrans du back-office. Aujourd'hui, le module se pilote par ses services PHP, décrits plus bas : analyse, réponses aux questions, lancement de la rédaction, validation du référentiel.

## Prérequis

- Thelia 3.3.0 ou plus.
- CsvImporter 2.1.0 ou plus, actif.
- Un module déposé après l'installation de la boutique n'a pas ses tables après `module:activate` : lancer `php bin/console module:schema:apply CatalogAssistant`, puis vider le cache.
- Pour les fonctions d'IA (analyse, rédaction, traduction, caractéristiques) : la couche IA de Thelia activée, une connexion à un fournisseur, et un modèle affecté à chaque gamme utilisée. La fusion, l'import et les corrections manuelles n'en ont pas besoin.
- Pour la rédaction : un worker qui consomme la file `async_heavy` de Messenger, comme pour un import.

### Les cinq usages d'IA

Chaque appel passe par la passerelle IA du cœur, sous un de ces usages. Dans les réglages IA de Thelia, chacun doit être actif et avoir un modèle : celui de sa gamme, ou un modèle épinglé pour lui seul. Le modèle doit savoir rendre une sortie structurée.

| Usage | Gamme | Sert à |
|---|---|---|
| `catalogassistant.file_analysis` | Advanced | lire un fichier inconnu et proposer un modèle |
| `catalogassistant.value_matching` | Fast | rapprocher familles, valeurs d'attribut et produits nouveaux des catégories et attributs de la boutique |
| `catalogassistant.product_writing` | Standard | rédiger les textes des fiches |
| `catalogassistant.product_translation` | Fast | traduire les textes des fiches |
| `catalogassistant.feature_reference` | Advanced | choisir, rapprocher et traduire les caractéristiques |

Quand la passerelle refuse l'appel (usage inactif ou sans modèle, modèle sans sortie structurée, budget épuisé, trop de requêtes, fournisseur injoignable, garde-fou, juridiction refusée, réponse inutilisable deux fois de suite), le module lève `Ai\AiCallFailed` avec un message clair pour le marchand, un `reason` et un `retryLater`. Rien n'est écrit pour une analyse ou un référentiel. Une rédaction se met en pause quand un nouvel essai peut aboutir (budget, requêtes, fournisseur), et s'arrête avec le motif sinon ; ce qui est déjà écrit reste écrit.

Ce sont des usages d'administration. Un budget mensuel d'usage à 0 (ou vide) veut dire que l'usage n'a pas de limite propre : seul le plafond mensuel global des réglages IA s'applique, s'il est posé. Pour bloquer un usage, il faut le désactiver, pas mettre son budget à 0.

## Modèle fournisseur

Un modèle décrit un fournisseur : comment reconnaître ses fichiers, comment les assembler, avec quel profil CsvImporter les importer. Il se lit et s'écrit en JSON ; l'exemple complet est `Resources/example/supplier-model.json`. Il se charge avec `Supplier\SupplierModelDefinition::fromArray()` et se garde avec `Supplier\SupplierModelRepository::save()` (un nom de modèle est unique, 100 caractères au plus).

Les clés :

- `name` et `version` : le nom du modèle, et son numéro de version (1 au moins).
- `recognition.headers` : les en-têtes du fichier principal, qui servent à reconnaître un dépôt. Ils sont mis en forme avant comparaison : minuscules, sans accent, toute suite de caractères qui ne sont ni lettres ni chiffres devient un `_`.
- `joinKey` : le nom de la colonne qui porte la clé d'article dans le fichier de travail. Les fichiers se rejoignent par elle.
- `decimalSeparator` : `.` ou `,` (ou `null`). C'est le séparateur des nombres du fournisseur, utilisé pour lire les fichiers et par le profil d'import.
- `files` : la liste des fichiers du dépôt. Le premier est le fichier principal. Chacun a :
  - `role` : une étiquette libre (`price`, `features`…) ;
  - `pattern` : un motif de nom de fichier avec jokers (`acme_tarif_*.xlsx`), sans tenir compte de la casse ; `null` accepte tous les fichiers du dépôt ;
  - `sheet` : la feuille d'un classeur, `null` pour la première ;
  - `layout` : `wide` (une ligne par article, une colonne par donnée) ou `long` (une ligne par article et par donnée, un nom et une valeur) ;
  - `key` : l'en-tête de la colonne qui porte la clé d'article dans ce fichier ;
  - pour un fichier `long` : `nameColumn`, `valueColumn`, et `keep`, la liste des noms à garder (sans `keep`, tous les noms le sont).
- `certaintyThreshold` : le seuil de certitude, entre 0 (exclu) et 1, 0,8 par défaut. Une proposition de l'IA au moins aussi sûre que le seuil peut être acceptée en bloc ; en dessous, elle reste une question ou met la fiche « à vérifier ».
- `defaultCategory` : le chemin de la catégorie par défaut (`Casques > Jet`, séparateur `>`), ou `null`. Elle sert aux produits dont aucune famille ni référence ne dit la catégorie.
- `categoryExclusions` : les noms de catégories de la boutique que l'assistant ne propose jamais (`Promotions`, `Marques`…). Vide par défaut.
- `writing` : la rédaction des fiches.
  - `mode` : `rewrite` (l'IA rédige à partir des données du fichier, défaut), `translate` (l'IA traduit les textes du fichier vers la langue par défaut de la boutique) ou `verbatim` (les textes du fichier sont écrits tels quels, après nettoyage, sans IA) ;
  - `examples` : trois exemples de description au plus, pour donner le style.
- `dictionaries` : des tables de correspondance, conservées avec le modèle.
  - `families` : famille du fichier vers chemin de catégorie ; `attributeValues` : valeur du fichier vers valeur d'attribut de la boutique, par attribut. L'analyse les remplit et en tire des règles `map` du profil. `units` est gardé tel quel : aucune étape ne l'applique.
  - `references` : référence d'un produit parent vers chemin de catégorie, pour un fichier sans colonne famille. Elle sert à ne plus redemander la catégorie, et est appliquée à l'import quand le profil peut lire la référence parent (voir les limites).
  - `features` : une entrée par caractéristique du fournisseur, clé exacte du nom. `keep` (la garder), `featureId` (celle de la boutique, `null` tant que rien n'est créé), `names` (nom par langue, `xx_XX`), `separator` (séparateur de valeurs multiples, ou `null`), `values` (valeur source vers valeur par langue), `templateIds` (gabarits où la rattacher) et `origin` : `ai`, `mapping` (table du marchand) ou `merchant`.
- `instruction` : le guide de rédaction du marchand, lu par la rédaction. Vide, le module suit une consigne professionnelle par défaut.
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

## Fusion et format long

`Merge\WorkFileBuilder::build($model, $paths, $filters)` lit les fichiers du dépôt et écrit le fichier de travail. Pour chaque fichier du modèle, tous les fichiers du dépôt dont le nom correspond au motif sont fusionnés ; un motif sans fichier refuse le dépôt.

- En largeur, la colonne clé est renommée du nom de `joinKey` et chaque autre colonne devient une colonne du fichier de travail. Une cellule vide n'est pas écrite. Si deux fichiers donnent la même colonne pour le même article, la dernière valeur lue gagne.
- En format long, chaque nom retenu devient une colonne. Plusieurs valeurs pour un même article et un même nom se joignent par `|`, sans doublon, dans l'ordre du fichier : c'est le format d'une caractéristique à plusieurs valeurs de CsvImporter.
- `$filters` est une table de fonctions par `role` de fichier. Une fonction reçoit les cellules d'une ligne lue et rend `false` pour l'écarter.
- Une ligne sans clé est écartée et comptée. Une ligne illisible est comptée et signalée (les vingt premiers problèmes sont gardés).
- Une clé compare octet pour octet : `DS393701` et `ds393701` sont deux articles. Une clé ou un nom de colonne de plus de 255 octets refuse le dépôt.
- Un article qui n'a aucune valeur dans la colonne `joinKey`, c'est-à-dire qu'aucun fichier en largeur ne connaît, n'est pas écrit ; le nombre en est rendu (`articlesWithoutKey`).
- Quand le regroupement du profil se fait par `keyColumns` (sans `parentColumn`), le fichier de travail gagne une colonne `Assistant parent reference`, qui porte la référence du produit parent calculée par le module. Ce nom est réservé : un fichier du dépôt qui l'a déjà refuse le dépôt.
- Le résultat est un objet `Merge\BuiltDeposit` : le chemin du fichier, un rapport (lignes lues, gardées, écartées, sans clé, illisibles, cellules écrites, colonnes) et le nombre d'articles.

Le fichier de travail est un CSV en UTF-8, séparé par `;`, avec une ligne par article classée par clé. Il est écrit dans `var/catalog-assistant/work/` (hors docroot, 0600). Une cellule qui commencerait par `=`, `+`, `-` ou `@` y est préfixée d'une apostrophe, que l'import retire. Les références restent du texte de bout en bout : `06015162` garde son zéro.

## Lancer l'import

`Import\ImportLauncher::launch($model, $workFilePath, $dryRun, $adminId, $workColumns)` fait importer le fichier de travail par CsvImporter.

1. Il construit le profil à partir du modèle, et le contrôle : il refuse un profil que CsvImporter refuserait, un profil qui nomme une colonne absente du fichier de travail (quand `$workColumns` est donné, avec les colonnes du rapport de fusion), ou des règles qui échouent sur les vingt premières lignes. Dans ces cas, aucun profil ni job n'est créé et le fichier de travail reste en place.
2. Il enregistre le profil sous le nom `Catalog assistant: <nom du modèle>` (séparateur `;`, UTF-8, séparateur décimal du modèle) et lie le modèle à ce profil. Aux lancements suivants, le même profil est mis à jour. S'il a été supprimé, un nouveau est créé sous un nom libre.
3. Il dépose le fichier de travail par `UploadStore::stageFromPath()` de CsvImporter (plafond de 512 Mo), crée le job en mode `create_or_update`, simulation ou non, puis le confie à la file de CsvImporter. Le fichier de travail est alors supprimé, le job ayant sa propre copie.
4. Il rend le job et `started`. Si la file n'a pas pu prendre le job, `started` est faux et le job reste en attente.

Un import lancé à la main depuis CsvImporter avec un profil qui n'est lié à aucun modèle n'intéresse pas ce module : ni garde des corrections, ni état de fiche, ni événement.

## Analyse d'un fichier inconnu et questions

Quand un fournisseur n'a pas de modèle, l'IA lit un échantillon de ses fichiers et en propose un. Quand elle n'est pas sûre, elle pose une question au marchand au lieu de trancher.

`Analysis\DepositAnalyzer::analyse(string $modelName, array $files, string $locale, array $exclusions = []): AnalysisOutcome` : `$files` est une liste de `Analysis\DepositInput(string $path, string $name)` (de 1 à 8 fichiers pour l'analyse d'un fournisseur inconnu), `$locale` la langue dans laquelle la boutique est lue (catégories, attributs), `$exclusions` des noms de catégories à ne jamais proposer pour un fournisseur inconnu. Il reconnaît d'abord le dépôt, puis :

- plusieurs modèles se valent (statut `ambiguous`) : il rend les deux candidats, sans appel à l'IA ;
- un modèle est reconnu (`recognized`) : il ne cherche que les valeurs nouvelles du dépôt ;
- aucun modèle (`analysed`) : l'IA lit le dépôt, puis les familles et les valeurs d'attribut nouvelles sont rapprochées de la boutique. Un fournisseur inconnu coûte donc deux appels ou plus.

`resolveNewValues(int $modelId, array $files, string $locale): AnalysisOutcome` fait la seconde étape seule pour un modèle choisi par le marchand. Le résultat, `Analysis\AnalysisOutcome`, porte le statut, le modèle, l'identifiant de la série de questions (`seriesId`), les candidats, le coût, le nombre de requêtes, le nombre de propositions appliquées sans question (`appliedWithoutQuestion`) et ce qui est reporté au dépôt suivant (`deferredReferences`, `deferredValues`).

Ce que l'IA propose, chaque fois avec une certitude et un motif : la cible de chaque colonne, des règles de transformation (essayées sur l'échantillon avant d'être retenues), le regroupement des lignes en produits (trois groupes d'exemple sont montrés), les lignes à écarter (un total en bas de fichier, une seconde ligne d'en-tête : détection par heuristique sur l'échantillon), la catégorie par défaut. Le profil final est généré par `ProfileGenerator` : une proposition qui le rendrait refusé par CsvImporter est renvoyée à l'IA avec la cause, sans texte du fichier.

Quand l'IA est appelée, et quand elle ne l'est pas :

- Le contenu des fichiers (échantillon de 30 lignes : 10 au début, 10 réparties, 10 à la fin ; cellules coupées à 120 caractères ; 24 000 caractères par fichier) n'est transmis que comme donnée non fiable, jamais dans les consignes.
- Un dépôt dont le fournisseur est connu et qui n'apporte aucune valeur nouvelle (famille, valeur d'attribut, produit) ne fait aucun appel.
- Une valeur déjà dans les dictionnaires du modèle n'est jamais redemandée. Les valeurs nouvelles partent par lots de 100 valeurs ou 16 000 caractères.
- Les produits sans colonne famille sont rapprochés par leurs titres (50 par appel), seulement quand le profil peut lire la référence du produit parent.
- Une catégorie exclue du modèle est refusée, que l'IA la propose ou non.
- Si l'appel échoue, `AiCallFailed` remonte et rien n'est écrit : ni série, ni modèle, ni dictionnaire.

Les questions. Une proposition devient une question quand elle crée quelque chose dans la boutique (une catégorie à créer est toujours une question), ou quand l'IA n'est pas assez sûre. Une série pose 20 questions au plus, les créations en premier, puis les propositions qui touchent le plus de lignes. Au-delà, la meilleure réponse est appliquée sans question, et la fiche concernée est marquée « à vérifier » quand la proposition est sous le seuil de certitude ou crée quelque chose.

`Analysis\SeriesService` mène la série :

- `answer(int $questionId, array $answer): void` écrit la réponse dans le modèle. La forme dépend de la question : colonne `{"field": <champ ou "ignore">, "name": …, "locale": …}` ; règle, regroupement, ligne écartée `{"accept": true}` (sinon la proposition est laissée) ; catégorie par défaut `{"category": <chemin ou null>}` ; famille ou référence `{"category": <chemin>}` ; valeur d'attribut `{"value": …}`. Lève `InvalidAnswer` pour une réponse refusée.
- `acceptAllAboveThreshold(int $seriesId): int` prend la réponse proposée de toutes les questions dont la certitude atteint le seuil du modèle, et rend leur nombre ;
- `finish(int $seriesId, bool $acceptUnanswered = false): SupplierModelDefinition` clôt la série et rend le modèle enregistré. Il lève `OpenQuestionsRemain` s'il reste des questions et que `$acceptUnanswered` est faux ; avec `true`, chaque question ouverte prend sa réponse proposée. Il lève `InvalidSupplierModel` si le modèle d'un fournisseur inconnu ne peut pas être importé tel quel, ou si son nom est pris.

`Analysis\SeriesRepository::find(int $id)` et `findQuestion(int $id)` relisent une série ou une question ; `Series::openQuestions()` liste les questions ouvertes ; `Question::$proposal` donne la phrase (`label()`), la réponse proposée, les autres choix, la certitude et le motif.

Ce qui est mémorisé :

- la série et ses questions (tables `catalog_assistant_analysis_series` et `catalog_assistant_analysis_question`). Pour un fournisseur inconnu, le modèle proposé reste dans la série et n'est enregistré, donc reconnu aux dépôts suivants, qu'à `finish` : un modèle à moitié confirmé ne doit pas être reconnu. Pour un modèle connu, chaque réponse est enregistrée aussitôt ;
- une série ouverte est reprise au dépôt suivant, sans nouvel appel : les questions déjà posées ne sont pas redemandées, les nouvelles s'ajoutent dans la limite de 20 ;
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
- Chaque langue cochée : un appel de traduction par lot de 8 fiches, depuis le texte de la langue par défaut tel qu'il est en base à ce moment. Une fiche sans texte dans la langue par défaut n'est pas traduite.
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

Table de correspondance du marchand (CSV ou xlsx, `$mappingTable`) : colonne 1, le nom chez le fournisseur ; colonne 2, le nom dans la langue par défaut ; colonnes suivantes, une par langue (`fr_FR`, `de_DE`…). Les en-têtes sont obligatoires. Cette table l'emporte sur l'IA (`origin: mapping`) : la décision ne passe pas par l'IA, et le nom du fournisseur n'est pas envoyé. Les valeurs de ces caractéristiques, et leurs noms manquants dans une langue cochée, sont en revanche traduits par l'IA comme les autres.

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

- Champs gardés : titre, description courte, description, les trois champs SEO, caractéristiques et catégorie.
- Suivent toujours le fichier : prix, prix promotionnel, stock, poids, EAN et marque. Le gabarit n'est pas gardé non plus.
- Un champ que le module n'a jamais écrit n'a pas d'empreinte : l'import peut le remplir. C'est le cas d'une fiche créée à la main, ou d'un champ qui était déjà identique au fichier.
- Chaque langue et chaque caractéristique ont leur empreinte : corriger une description en français ne protège pas celle en anglais.
- Les textes rédigés ou traduits par l'assistant gardent aussi leur empreinte, avec l'origine « rédigé par l'assistant ». Un import ne les réécrit pas avec le texte du fichier. Le champ est conservé sans avertissement par ligne : le rapport d'import porte une seule ligne de synthèse par motif (`%count champs ont été conservés : rédigé par l'assistant`). Une correction manuelle, elle, reste signalée ligne par ligne (`manually edited`).
- Si le texte du fichier (langue par défaut) change, la fiche repart en attente de rédaction, même quand le champ n'a pas été réécrit : au prochain lancement, les textes sont rédigés de nouveau depuis le nouveau fichier. Un texte corrigé à la main reste exclu de cette réécriture : les autres champs de la fiche sont réécrits, pas celui-là.
- La rédaction suit la même règle que l'import. Un champ qu'elle a écrit et qu'on a corrigé depuis n'est pas écrasé. Un champ qu'elle n'a jamais écrit n'est écrasé que s'il est vide ou égal au texte du fichier : sinon il peut être de la main d'un humain.
- La traduction suit le texte de la langue par défaut. Quand une langue est cochée pour la traduction, le texte du fichier dans cette langue n'est plus lu pour la fiche : seule la langue par défaut commande. Exemple : le fichier a une colonne de titre allemand, le marchand coche l'allemand, l'assistant traduit depuis le français ; si le fournisseur ne change plus tard que le titre allemand, la ligne ne change rien d'autre pour l'import, et rien n'est retraduit. Dès que le texte en langue par défaut change, la fiche repart et la traduction est refaite.
- La simulation refuse exactement comme l'import réel, sans rien écrire.
- Les empreintes disparaissent avec le produit.

## État des fiches

L'état de chaque fiche vit dans la table `catalog_assistant_sheet_state` du module, jamais dans une catégorie de la boutique. Les états prévus sont `imported`, `to_review`, `validated` et `online`, avec la liste des champs à revoir et le modèle d'origine.

Dans cette version :

- `imported` est posé quand un import d'un modèle crée un produit. Ce produit est mis hors ligne en même temps. Une fiche déjà existante garde sa visibilité et son état ; une fiche déjà en ligne reste en ligne.
- `to_review` est posé, avec la liste des champs à revoir, par une marque « à vérifier » posée à l'analyse, et par la rédaction quand l'IA n'a pas su donner un texte utilisable pour la fiche. Une fiche `validated` ou `online` garde son état dans les deux cas ; pour la rédaction, le motif reste sur la fiche de l'exécution.
- `validated` et `online` ne sont posés par aucun traitement ; `Sheet\SheetStateRepository` permet à un module de projet de les poser et de les relire.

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

## Volumétrie

Le module ne garde jamais un fichier entier en mémoire. Les fichiers du dépôt sont lus en flux. Leurs cellules passent par la table `catalog_assistant_work_row` (une ligne par cellule), insérées par paquets de 500, puis relues article par article et écrites dans le fichier de travail. La table est vidée par tranches de 5 000 à la fin, y compris quand la fusion échoue ; un processus tué en cours de route peut laisser les lignes de son lot, qu'aucun nettoyage de cette version ne retire.


## Limites connues

- Catégories associées : l'IA peut proposer qu'un produit appartienne à d'autres catégories que la principale, quand elle en est sûre. Ces catégories sont gardées dans la proposition, mais ne sont pas écrites : CsvImporter ne pose qu'une catégorie par produit à l'import.
- Caractéristiques à valeurs multiples : la règle `map` traduit les cellules entières. Une combinaison de valeurs qu'aucun fichier déjà lu n'a montrée n'est pas traduite à l'import : elle est écrite telle que le fournisseur l'a écrite. Lancer `prepare` avant l'import ajoute les combinaisons du nouveau dépôt.
- Estimation du coût d'une rédaction qui n'a pas encore d'historique : calculée sur le prix du modèle affecté à l'usage, sans vérifier la connexion ni la devise. Elle est donnée comme estimée, avec des constantes qui n'ont pas été calées sur des mesures réelles. Dès que des appels ont eu lieu, la moyenne des 10 derniers la remplace.
- Catégories par référence : elles ne sont appliquées à l'import que si le profil peut lire la référence du produit parent. Quand une règle (hors filtre) réécrit une colonne qui sert au regroupement, le profil garde le regroupement de l'importeur et `dictionaries.references` n'est pas appliqué ; seule la catégorie par défaut l'est.
- Bornes des valeurs : l'analyse suit au plus 2 000 valeurs nouvelles par colonne et 2 000 références nouvelles par passage. Au-delà, les valeurs sont différées au dépôt suivant (`deferredValues`, `deferredReferences`). La borne est partagée entre valeurs connues et nouvelles. Le référentiel de caractéristiques décide 600 caractéristiques au plus par passage, le reste attend le passage suivant, et traduit au plus 60 valeurs par caractéristique : au-delà, la caractéristique est traitée comme du texte libre.
- Les valeurs nouvelles ne sont lues que dans les fichiers en largeur, et seuls les attributs que la boutique a déjà sont contrôlés. Un fichier en format long, ou un attribut absent de la boutique, ne pose pas de question.
- À l'analyse, les règles proposées ne sont essayées que sur l'échantillon du fichier principal. Un total en bas de fichier ou une seconde ligne d'en-tête sont repérés par heuristique sur l'échantillon, et peuvent échapper à la détection.
- `dictionaries.units` est gardé avec le modèle mais aucune étape ne l'applique.
- Mode `translate` : la langue du fichier n'est pas portée par le modèle, l'IA la reconnaît d'elle-même.
- Un worker de rédaction lent, mais vivant, dont le battement dépasse 25 minutes peut être doublé par une reprise. Seul garde-fou : une fiche déjà à jour est close sans appel. Un worker dépossédé qui était entre son dernier battement et l'écriture des textes d'un lot peut encore écrire ce lot, déjà payé.
- Aucun écran : l'analyse, les réponses aux questions, la rédaction et le référentiel se pilotent par les services PHP ci-dessus.
