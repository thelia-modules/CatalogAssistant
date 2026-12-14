<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

return [
    'The AI budget of the shop is spent for now. Resume once the budget is raised in the AI settings of Thelia, or next month.' => 'Le budget IA de la boutique est épuisé pour le moment. Reprenez quand il aura été relevé dans les réglages IA de Thelia, ou le mois prochain.',
    'This AI feature is turned off, or no AI connection and model is set up for it. Turn it on and check the connection in the AI settings of Thelia.' => 'Cette fonction IA est désactivée, ou aucune connexion ni aucun modèle IA ne lui est affecté. Activez-la et vérifiez la connexion dans les réglages IA de Thelia.',
    'The model set up for this AI feature cannot return structured answers. Choose a model that supports structured output in the AI settings of Thelia.' => 'Le modèle affecté à cette fonction IA ne sait pas rendre de réponse structurée. Choisissez un modèle qui gère la sortie structurée dans les réglages IA de Thelia.',
    'Too many AI requests were sent in a short time. Wait a few minutes and try again.' => 'Trop de requêtes IA ont été envoyées en peu de temps. Patientez quelques minutes puis recommencez.',
    'The AI provider does not answer right now. Try again in a few minutes.' => 'Le fournisseur d\'IA ne répond pas pour le moment. Réessayez dans quelques minutes.',
    'A safety check of the shop stopped this AI request. Check the content of the supplier file and try again.' => 'Un contrôle de sécurité de la boutique a arrêté cette requête IA. Vérifiez le contenu du fichier fournisseur puis recommencez.',
    'The AI settings of the shop only allow providers in the European Union, and the connection of this AI feature is not one. Choose another connection, or change that setting, in the AI settings of Thelia.' => 'Les réglages IA de la boutique n\'autorisent que des fournisseurs de l\'Union européenne, et la connexion de cette fonction IA n\'en est pas un. Choisissez une autre connexion, ou changez ce réglage, dans les réglages IA de Thelia.',
    'The AI answered twice with a result the module could not use. Try again, and tell the person who looks after the shop if it lasts.' => 'L\'IA a répondu deux fois par un résultat que le module n\'a pas pu exploiter. Recommencez, et prévenez la personne qui s\'occupe de la boutique si cela dure.',
    'The key of the AI connection cannot be read. Enter it again in the AI settings of Thelia.' => 'La clé de la connexion IA est illisible. Saisissez-la de nouveau dans les réglages IA de Thelia.',
    'The AI could not be reached. Try again, and tell the person who looks after the shop if it lasts.' => 'L\'IA n\'a pas pu être jointe. Recommencez, et prévenez la personne qui s\'occupe de la boutique si cela dure.',
    'The writing stopped on an unexpected error. Try again, and tell the person who looks after the shop if it lasts.' => 'La rédaction s\'est arrêtée sur une erreur inattendue. Recommencez, et prévenez la personne qui s\'occupe de la boutique si cela dure.',
    'The file gives no data to write this sheet from.' => 'Le fichier ne donne aucune donnée pour rédiger cette fiche.',
    'This supplier model does not exist.' => 'Ce modèle fournisseur n\'existe pas.',
    'The languages to translate into must be active languages of the shop, other than its default language.' => 'Les langues de traduction doivent être des langues actives de la boutique, autres que sa langue par défaut.',
    'There is no writing run with this number.' => 'Il n\'existe aucune rédaction portant ce numéro.',
    'Only a writing run that waits, is paused or has failed can be started again.' => 'Seule une rédaction en attente, en pause ou en échec peut être relancée.',
    'The run lost its worker, and its sheets went to a new run.' => 'La rédaction a perdu son exécutant, et ses fiches sont passées à une nouvelle rédaction.',
    'manually edited' => 'modifié à la main',
    'no category' => 'sans catégorie',
    'no title' => 'sans titre',
    'written by the assistant' => 'rédigé par l\'assistant',
    'The column "%column%" holds: %target%' => 'La colonne « %column% » contient : %target%',
    'Apply this rule to the column "%column%": %description%' => 'Appliquer cette règle à la colonne « %column% » : %description%',
    'Gather the lines into products by: %description%' => 'Regrouper les lignes en produits selon : %description%',
    'Leave out the line "%value%" of the column "%column%": %description%' => 'Écarter la ligne « %value% » de la colonne « %column% » : %description%',
    'Put the products in the category "%category%" when nothing says better' => 'Ranger les produits dans la catégorie « %category% » quand rien d\'autre ne le précise',
    'Create the category "%category%" for the family "%value%"' => 'Créer la catégorie « %category% » pour la famille « %value% »',
    'Put the family "%value%" in the category "%category%"' => 'Ranger la famille « %value% » dans la catégorie « %category% »',
    'The value "%value%" of the attribute "%attribute%" is not known in the shop: use "%target%"' => 'La valeur « %value% » de l\'attribut « %attribute% » est inconnue de la boutique : utiliser « %target% »',
    'Create the category "%category%" for the products of the reference "%value%"' => 'Créer la catégorie « %category% » pour les produits de la référence « %value% »',
    'Put the products of the reference "%value%" in the category "%category%"' => 'Ranger les produits de la référence « %value% » dans la catégorie « %category% »',
    'This line looks like a total' => 'Cette ligne ressemble à un total',
    'This line looks like a second line of header: it holds no number, the lines below do' => 'Cette ligne ressemble à une seconde ligne d\'en-tête : elle ne contient aucun nombre, celles du dessous en contiennent',
    'Line %line% of the mapping table cannot be read.' => 'La ligne %line% de la table de correspondance est illisible.',
    'Line %line% of the mapping table gives to a second feature the name of a previous line: two features of the supplier cannot become the same feature.' => 'La ligne %line% de la table de correspondance donne à une seconde caractéristique le nom d\'une ligne précédente : deux caractéristiques du fournisseur ne peuvent pas devenir la même caractéristique.',
    'Line %line% of the mapping table has a name longer than 255 characters.' => 'La ligne %line% de la table de correspondance contient un nom de plus de 255 caractères.',
    'Line %line% of the mapping table has no supplier name or no name in the default language.' => 'La ligne %line% de la table de correspondance n\'a pas de nom fournisseur ou pas de nom dans la langue par défaut.',
    'The column "%column%" of the mapping table is not a language: the columns after the second are named by their locale, such as de_DE.' => 'La colonne "%column%" de la table de correspondance n\'est pas une langue : les colonnes après la deuxième portent le nom de leur locale, par exemple de_DE.',
    'The language "%column%" appears twice in the mapping table, or is the default language of the shop, which is the second column.' => 'La langue "%column%" apparaît deux fois dans la table de correspondance, ou est la langue par défaut de la boutique, qui est la deuxième colonne.',
    'The mapping table cannot be read: save it as a CSV file or an xlsx workbook.' => 'La table de correspondance est illisible : enregistrez-la en fichier CSV ou en classeur xlsx.',
    'The mapping table has no row below its headers: the first row holds the headers, the next ones the features.' => 'La table de correspondance n\'a aucune ligne sous ses en-têtes : la première ligne porte les en-têtes, les suivantes les caractéristiques.',
    'The mapping table holds more than %limit% rows.' => 'La table de correspondance contient plus de %limit% lignes.',
    'The mapping table needs two columns at least: the name in the supplier file, then the name in the default language.' => 'La table de correspondance demande au moins deux colonnes : le nom dans le fichier fournisseur, puis le nom dans la langue par défaut.',
    'The name "%name%" of the mapping table is already the name of another feature to keep.' => 'Le nom "%name%" de la table de correspondance est déjà le nom d\'une autre caractéristique à garder.',
    'The supplier feature of line %line% of the mapping table is already in a previous line.' => 'La caractéristique fournisseur de la ligne %line% de la table de correspondance figure déjà dans une ligne précédente.',
];
