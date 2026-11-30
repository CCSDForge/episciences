# Nouvelle version envoyée depuis une archive ouverte pendant le traitement de l'article

Un auteur peut déposer une nouvelle version de son article sur une archive ouverte (HAL par exemple) et l'envoyer à la revue (COAR Notify)
alors que l'article est en cours de traitement et que la revue ne lui a pas demandé de nouvelle version :
par exemple pendant la relecture ou la préparation de copie.

## Ce que fait Episciences

- La version n'est **pas importée** : l'article reste dans la version et le statut où il se trouve.
- La notification n'est **jamais retraitée automatiquement**, même si la revue demande plus tard une
  nouvelle version : la version déposée en avance n'est pas forcément celle que la revue attend.
- Si l'article est encore en cours de traitement, deux courriels automatiques sont envoyés :
  - à l'auteur (co-auteurs en copie) : « Votre article est en cours de traitement : votre nouvelle
    version n'a pas été prise en compte »
    (template `inbox_anticipated_version_author_copy`) ;
  - aux rédacteurs et préparateurs de copie de l'article, selon les réglages de notification de la
    revue : « Nouvelle version déposée sur l'archive ouverte pendant le traitement de l'article »
    (template `inbox_anticipated_version_editor_copy`).

  Les deux courriels donnent le lien vers la version déposée sur l'archive ouverte.
- Pour un article publié, refusé, abandonné, obsolète, supprimé ou supprimé par la revue, personne n'est prévenu.
- Ne sont pas concernés les articles dont la version peut encore être remplacée (soumis, en attente
  de relecture sans relecture commencée, prêts à publier après préparation de copie, mise en forme validée par
  l'auteur en attente de publication) : la nouvelle version remplace alors la version en cours, comme avant.

## Que faire

- **La revue veut cette version** : elle demande une nouvelle version à l'auteur depuis la page de
  gestion de l'article. L'auteur renvoie ensuite la version depuis l'archive ouverte ; elle est alors importée.
- **La revue ne la veut pas** : rien à faire. L'article continue son traitement.

## Personnaliser les courriels

Les deux templates se modifient comme les autres dans le menu *Mails > Templates*,
groupe « Article - soumission ».
