# Archive ouverte indisponible — Guide utilisateur

*[English](user-guide-unavailable-repository.en.md) · [Français](user-guide-unavailable-repository.fr.md)*

Ce guide explique ce qui se passe quand l'archive ouverte d'un article (arXiv, HAL…) ne répond pas au moment où
l'équipe de la revue met à jour ses métadonnées ou modifie sa version.

## En bref

| Points clés | |
|---|---|
| Quand ? | L'archive ouverte est saturée, trop lente ou temporairement en panne. |
| Articles arXiv | Les métadonnées sont lues chez DataCite, comme à la soumission. Un message le signale. |
| Autres archives (HAL…) | Pas de source de secours : rien n'est modifié, il faut réessayer plus tard. |
| Document inconnu de l'archive | Ce n'est pas une indisponibilité : le message d'erreur habituel est affiché. |

## Mettre à jour les métadonnées

Bouton **Mettre à jour les métadonnées**, sur la page de l'article ou sa page de gestion.

- **L'archive répond** : mise à jour habituelle à partir de l'archive.
- **arXiv ne répond pas, DataCite répond** : les métadonnées sont mises à jour à partir de DataCite et ce message
  s'affiche :
  « L'archive ouverte ne répond pas pour le moment : les métadonnées de cet article ont été lues chez DataCite.
  La prochaine mise à jour les relira dans l'archive ouverte. »
  DataCite donne les mêmes informations qu'arXiv (titre, auteurs, résumé, catégories). Les classes MSC de la notice
  sont celles fournies par DataCite ; les classes MSC enregistrées pour l'article ne changent pas.
- **Ni l'archive ni DataCite ne répondent** (ou archive sans source de secours) : les métadonnées ne sont pas
  modifiées et ce message s'affiche :
  « L'archive ouverte ne répond pas pour le moment : les métadonnées de cet article n'ont pas été modifiées.
  Veuillez réessayer plus tard. »

## Modifier la version d'un article arXiv

Bouton **Modifier** (icône crayon) à côté de la dernière version, sur la page de gestion de l'article.

- **Liste des versions** : si arXiv ne répond pas, les versions sont lues chez DataCite. DataCite est mis à jour
  quelques heures après arXiv : une version tout juste en ligne peut manquer, et le formulaire peut alors afficher
  « La version actuelle est la version la plus récente. ». Réessayer quand arXiv répond.
- **Ni arXiv ni DataCite ne répondent à l'ouverture du formulaire** : aucune version n'est proposée, la nouvelle
  version ne peut donc pas être enregistrée. Ce message s'affiche :
  « L'archive ouverte ne répond pas pour le moment : ses versions n'ont pas pu être lues. Veuillez réessayer plus
  tard. »
- **Enregistrement de la nouvelle version** :
  - si les métadonnées sont lues chez DataCite, la version est enregistrée et le même message qu'à la mise à jour
    s'affiche (« … ont été lues chez DataCite … ») ;
  - si arXiv et DataCite cessent de répondre entre l'ouverture du formulaire et l'enregistrement, la nouvelle
    version (et le statut choisi) restent enregistrés, mais pas ses métadonnées. Ce message s'affiche :
    « La nouvelle version a bien été enregistrée, mais une partie de ses données (fichiers, données liées, auteurs
    ou enrichissements) n'a pas pu être enregistrée : mettez à jour ses métadonnées depuis la page de l'article. »
    Cliquer plus tard sur **Mettre à jour les métadonnées**.

## Que faire

- Après un message « lues chez DataCite » : rien d'obligatoire. Pour retrouver la notice d'arXiv, cliquer à nouveau
  sur **Mettre à jour les métadonnées** quand arXiv répond.
- Après un message « réessayer plus tard » : attendre quelques minutes, puis recommencer.
