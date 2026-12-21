# Licence d'un article — Guide utilisateur

*[English](user-guide-paper-license.en.md) · [Français](user-guide-paper-license.fr.md)*

Ce guide explique d'où vient la licence d'un article, ce qu'elle devient d'une version à l'autre et
quand une alerte s'affiche sur la page de gestion de l'article.

## En bref

| À retenir | |
|---|---|
| D'où vient la licence ? | De l'archive où l'article est déposé (HAL, arXiv, Zenodo…), récupérée à la soumission. |
| Qui peut la modifier ? | Les secrétaires de rédaction, administrateurs et rédacteurs en chef de la revue, depuis la page de gestion de l'article. |
| Et pour une nouvelle version ? | Elle reçoit la licence de l'archive, comme une 1re version, même si la revue avait choisi la licence de la version précédente. Sans licence dans l'archive, elle reste sans licence. Une version temporaire reprend la licence de la version dont elle est issue. |
| Quand une alerte s'affiche-t-elle ? | Une fois l'article accepté, si sa licence manque, n'est pas reconnue ou ne fait pas partie des licences autorisées par la revue. |

## D'où vient la licence d'un article ?

À la soumission, Episciences récupère la licence déclarée dans l'archive où l'article est déposé.

| Archive | Origine de la licence |
|---|---|
| HAL, arXiv, Zenodo, ARCHE, BAOBAB | Interrogation de l'archive au moment de l'enregistrement |
| bioRxiv, medRxiv, Dataverse (DaRUS, Recherche Data Gouv), DSpace (RepositóriUM), Cryptology ePrint | Métadonnées de l'archive lues lors de la recherche du document |
| Autres archives (ex. Software Heritage) | Aucune : la revue définit la licence à la main |

Seules les adresses web (http ou https) et les identifiants [SPDX](https://spdx.org/licenses/)
(ex. `CC-BY-4.0`) sont retenus. Une mention libre comme « Tous droits réservés » est ignorée :
l'article reste alors sans licence et l'alerte « Licence manquante » invite la revue à la définir.

Quand les métadonnées de l'archive citent plusieurs licences (par exemple les conditions d'utilisation d'un jeu
de données, avec une licence pour le logiciel et une autre pour les données) :

- une même licence citée plusieurs fois compte une seule fois ; un lien vers un fichier de licence est ignoré
  quand une licence reconnue est aussi citée (un fichier de licence cité seul est retenu) ;
- si plusieurs licences différentes restent, seules celles qui correspondent au type de document sont gardées :
  licences logicielles (MIT, GPL, BSD…) pour un logiciel, licences de contenus et de données (Creative Commons,
  Etalab…) pour les autres documents ;
- s'il en reste une seule, elle est retenue ; sinon l'article reste sans licence et la revue la choisit (une
  licence enregistrée depuis des métadonnées antérieures de l'archive est retirée, une licence choisie par la revue
  est gardée).

Pour HAL, qui donne une licence par fichier, la licence retenue est celle du fichier principal.

Pour DSpace, le droit d'accès (« open access », « restricted access ») n'est pas une licence : la condition de
licence de la notice et les mentions de droits qui ne sont pas un droit d'accès sont lues.

Une licence GNU (GPL, LGPL, AGPL) donnée avec sa seule version, par exemple « GPL-3.0 » ou l'adresse de son texte,
est enregistrée pour cette version seulement (`GPL-3.0-only`) ; « ou ultérieure » (`GPL-3.0-or-later`, `GPL-3.0+`)
est gardé quand l'archive l'indique.

La licence est aussi mise à jour quand on met à jour les métadonnées de l'article depuis sa page de gestion.

## Une licence choisie par la revue

Quand la revue modifie la licence d'un article (voir [Modifier la licence](#modifier-la-licence-dun-article)), ce choix :

- n'est **jamais remplacé** par la licence de l'archive lors d'une mise à jour des métadonnées ;
- ne vaut que pour **cette version** : une nouvelle version reçoit la licence de l'archive
  (voir [Nouvelle version d'un article](#nouvelle-version-dun-article)).

## Nouvelle version d'un article

Chaque version a sa propre licence. Quand l'auteur dépose une nouvelle version :

| Situation | Licence de la nouvelle version |
|---|---|
| L'archive renvoie une licence | Celle de l'archive, même si la revue avait choisi la licence de la version précédente |
| L'archive ne renvoie rien | Aucune : la revue peut la définir (voir [Modifier la licence](#modifier-la-licence-dun-article)) |

La licence de la version précédente n'est pas recopiée. Seule exception : une version temporaire (réponse
à une demande de modifications sans nouveau dépôt dans l'archive) reprend la licence de la version dont
elle est issue, y compris une licence choisie par la revue.

## Modifier la licence d'un article

1. Ouvrez la page de gestion de l'article.
2. À la ligne **Licence :**, cliquez sur **Modifier**. Si l'article n'a pas de licence, vous pouvez aussi
   cliquer sur **Définir la licence** dans l'alerte « Licence manquante ».
3. Choisissez la licence puis cliquez sur **Enregistrer**.

Si la revue a des licences autorisées, seules celles-ci sont proposées. Deux options s'y ajoutent toujours :

- **Aucune licence (protégé par le droit d'auteur/autrice)**, en tête de liste, pour un article que la revue publie
  sans licence : il est alors affiché et exporté sans licence, et l'alerte « Licence manquante » disparaît ;
- la licence actuelle de l'article quand elle ne fait pas partie des licences proposées, pour ne pas la perdre,
  suivie de la mention « licence actuelle, hors des licences proposées ». Seule une licence reconnue est
  proposée : une licence qui n'est pas reconnue comme licence SPDX n'apparaît pas dans la liste.

Si l'article n'a pas de licence reconnue, la licence par défaut de la revue est présélectionnée.

La modification apparaît dans l'historique de l'article (« Licence mise à jour »).

## Alertes sur la page de l'article

Une fois l'article accepté, une alerte s'affiche en haut de sa page de gestion quand sa licence pose
problème. Aucune alerte n'est affichée pour une version temporaire ni pour un article pas encore accepté.

| Situation | Alerte |
|---|---|
| L'article n'a pas de licence | **Licence manquante** |
| La revue a des licences autorisées et la licence de l'article n'en fait pas partie (ou n'est pas reconnue) | **Licence non conforme** |
| La revue n'a pas de licences autorisées et la licence de l'article n'est pas reconnue comme licence SPDX | **Licence non reconnue** |

Une alerte n'empêche pas la publication : elle invite à vérifier la licence. Elle disparaît dès que
l'article a une licence acceptée par la revue.

La licence par défaut et les licences autorisées de la revue se règlent depuis le menu
**Revue › Licences** (adresse `/review/licenses`).
