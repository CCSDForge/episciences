# Auteurs d'un article — Guide utilisateur

*[English](user-guide-paper-authors.en.md) · [Français](user-guide-paper-authors.fr.md)*

Ce guide explique d'où viennent les auteurs affichés sur la page d'un article, ce qu'ils deviennent quand
les métadonnées sont mises à jour ou qu'une nouvelle version est soumise, et ce que deviennent les ORCID et
affiliations ajoutés à la main.

## En bref

| Points clés | |
|---|---|
| D'où viennent les auteurs ? | De l'archive où l'article est déposé (HAL, arXiv, Zenodo…). |
| Qui décide de la liste et des noms ? | L'archive : la liste, l'ordre et les noms (prénoms compris) sont ceux de l'archive. |
| Et les ORCID et affiliations ajoutés à la main ? | Ils sont conservés pour les mêmes auteurs quand les auteurs sont mis à jour depuis l'archive, même si l'archive donne un autre ORCID. |
| Quand les auteurs sont-ils mis à jour ? | À la soumission d'une nouvelle version, et à la mise à jour des métadonnées de la dernière version. |
| Et les versions précédentes ? | Si une nouvelle version change la liste des auteurs, chaque version précédente garde sa propre liste. |

## D'où viennent les auteurs ?

À la soumission, Episciences reprend les auteurs de l'archive où l'article est déposé. Pour HAL, la notice
détaillée du document est utilisée quand elle donne les mêmes auteurs : elle fournit les prénoms complets
(seconds prénoms compris), les ORCID et les affiliations.

Les auteurs peuvent ensuite être complétés :

- automatiquement, avec les ORCID et affiliations trouvés dans HAL ou dans l'OpenAIRE Research Graph ;
- à la main, depuis la page de l'article : bouton **Mettre à jour les ORCID** et affiliations de chaque auteur.

## Mise à jour des auteurs

Les auteurs sont mis à jour depuis l'archive :

- à la soumission d'une **nouvelle version** ;
- à la **mise à jour des métadonnées** depuis la page de l'article (dernière version uniquement).

L'archive décide de la liste des auteurs, de leur ordre et de leurs noms. Par exemple, un auteur enregistré
avec une initiale (« J. Doe ») reçoit le prénom donné par l'archive (« Jane Doe »).

Les ORCID et affiliations déjà enregistrés, ajoutés à la main ou par un enrichissement précédent, sont
**conservés** pour les mêmes auteurs : un auteur est reconnu par son ORCID, sinon par son nom de famille
avec un prénom compatible (« J. » et « Jean » sont le même auteur, « Wei Wang » et « Li Wang » sont deux
auteurs). Quand l'auteur reste à la même place, un ORCID enregistré est conservé même si l'archive en
donne un autre ; l'écart est journalisé, et l'ORCID peut être corrigé depuis la page de l'article.

Un auteur dont le nom est écrit trop différemment par l'archive (par exemple « van der Berg » et
« Berg ») n'est pas reconnu : son ORCID et ses affiliations enregistrés ne sont pas reportés sur la
nouvelle liste. Ils sont journalisés, pour que la revue puisse les ajouter de nouveau depuis la page de
l'article.

Si l'archive ne donne aucun auteur, les auteurs enregistrés restent tels quels.

## Nouvelle version avec d'autres auteurs

Quand une nouvelle version ajoute, retire ou réordonne des auteurs :

- la page de l'article de la nouvelle version affiche la nouvelle liste ;
- chaque version précédente continue d'afficher sa propre liste d'auteurs, avec ses ORCID et affiliations.

Quand une nouvelle version garde les mêmes auteurs dans le même ordre, seuls leurs noms ou leurs
informations sont mis à jour (par exemple « J. Doe » devient « Jane Doe ») : les versions précédentes
affichent alors elles aussi les noms mis à jour, car elles partagent la liste de la dernière version.

Pour un article qui avait déjà plusieurs versions avant cette mise à jour d'Episciences, les versions
précédentes gardent la liste enregistrée au moment du premier changement, qui peut différer de celle de
leur soumission.

Les boutons ORCID et affiliations modifient les auteurs de la dernière version : ils ne sont pas affichés
sur une version précédente dont la liste d'auteurs diffère. Si la liste des auteurs change pendant que la
page est ouverte (nouvelle version soumise entre-temps), les modifications sont refusées : rechargez la
page puis recommencez.
