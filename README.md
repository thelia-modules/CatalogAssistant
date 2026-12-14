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
- l'événement `ProductSheetWrittenEvent`, pour un module de projet.

Prévu : l'analyse automatique d'un fichier inconnu pour en tirer un modèle, la rédaction des textes des fiches, et les écrans du back-office. Rien de cela n'est dans cette version : aujourd'hui, le module se pilote par ses services PHP.

## Prérequis

- Thelia 3.3.0 ou plus.
- CsvImporter 2.1.0 ou plus, actif.
- Un module déposé après l'installation de la boutique n'a pas ses tables après `module:activate` : lancer `php bin/console module:schema:apply CatalogAssistant`, puis vider le cache.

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
- `dictionaries` : `families`, `attributeValues` et `units`, des tables de correspondance. Ils sont conservés avec le modèle et rendus tels quels ; aucune étape de cette version ne les applique encore.
- `instruction` : la consigne de rédaction du fournisseur. Même statut que les dictionnaires : gardée, pas encore utilisée.
- `profile` : le profil CsvImporter version 2 (colonnes, règles, regroupement, déclinaison par défaut), écrit dans le modèle. Le module ne le déduit pas : il le contrôle et l'envoie à CsvImporter. Son format est décrit dans le README de CsvImporter. Il lit le fichier de travail, qui est un texte sans feuille ; ses colonnes portent les noms de colonnes de la fusion.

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
- Le résultat est un objet `Merge\BuiltDeposit` : le chemin du fichier, un rapport (lignes lues, gardées, écartées, sans clé, illisibles, cellules écrites, colonnes) et le nombre d'articles.

Le fichier de travail est un CSV en UTF-8, séparé par `;`, avec une ligne par article classée par clé. Il est écrit dans `var/catalog-assistant/work/` (hors docroot, 0600). Une cellule qui commencerait par `=`, `+`, `-` ou `@` y est préfixée d'une apostrophe, que l'import retire. Les références restent du texte de bout en bout : `06015162` garde son zéro.

## Lancer l'import

`Import\ImportLauncher::launch($model, $workFilePath, $dryRun, $adminId, $workColumns)` fait importer le fichier de travail par CsvImporter.

1. Il construit le profil à partir du modèle, et le contrôle : il refuse un profil que CsvImporter refuserait, un profil qui nomme une colonne absente du fichier de travail (quand `$workColumns` est donné, avec les colonnes du rapport de fusion), ou des règles qui échouent sur les vingt premières lignes. Dans ces cas, aucun profil ni job n'est créé et le fichier de travail reste en place.
2. Il enregistre le profil sous le nom `Catalog assistant: <nom du modèle>` (séparateur `;`, UTF-8, séparateur décimal du modèle) et lie le modèle à ce profil. Aux lancements suivants, le même profil est mis à jour. S'il a été supprimé, un nouveau est créé sous un nom libre.
3. Il dépose le fichier de travail par `UploadStore::stageFromPath()` de CsvImporter (plafond de 512 Mo), crée le job en mode `create_or_update`, simulation ou non, puis le confie à la file de CsvImporter. Le fichier de travail est alors supprimé, le job ayant sa propre copie.
4. Il rend le job et `started`. Si la file n'a pas pu prendre le job, `started` est faux et le job reste en attente.

Un import lancé à la main depuis CsvImporter avec un profil qui n'est lié à aucun modèle n'intéresse pas ce module : ni garde des corrections, ni état de fiche, ni événement.

## Corrections manuelles respectées

Après chaque ligne écrite, le module garde l'empreinte (SHA-256) de chaque valeur gardée qu'il vient d'écrire, par produit, champ, langue, et nom pour une caractéristique. Avant qu'un import suivant écrase l'un de ces champs, la valeur en base est comparée à son empreinte : si elle diffère, quelqu'un l'a corrigée depuis, et le champ est laissé tel quel. Le rapport porte alors l'avertissement que le champ a été conservé, avec le motif `manually edited`.

- Champs gardés : titre, description courte, description, les trois champs SEO, caractéristiques et catégorie.
- Suivent toujours le fichier : prix, prix promotionnel, stock, poids, EAN et marque. Le gabarit n'est pas gardé non plus.
- Un champ que le module n'a jamais écrit n'a pas d'empreinte : l'import peut le remplir. C'est le cas d'une fiche créée à la main, ou d'un champ qui était déjà identique au fichier.
- Chaque langue et chaque caractéristique ont leur empreinte : corriger une description en français ne protège pas celle en anglais.
- La simulation refuse exactement comme l'import réel, sans rien écrire.
- Les empreintes disparaissent avec le produit.

## État des fiches

L'état de chaque fiche vit dans la table `catalog_assistant_sheet_state` du module, jamais dans une catégorie de la boutique. Les états prévus sont `imported`, `to_review`, `validated` et `online`, avec la liste des champs à revoir et le modèle d'origine.

Dans cette version, seul `imported` est posé, quand un import d'un modèle crée un produit. Ce produit est mis hors ligne en même temps. Une fiche déjà existante garde sa visibilité et son état ; une fiche déjà en ligne reste en ligne. Les trois autres états ne sont posés par aucun traitement pour l'instant ; `Sheet\SheetStateRepository` permet à un module de projet de les poser et de les relire.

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

