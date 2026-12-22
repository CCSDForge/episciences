# Relance « Invitation de relecteur expirée »

Issue : [#480](https://github.com/CCSDForge/episciences/issues/480)

Quand un relecteur ne répond pas à une invitation, celle-ci expire : le lien d'invitation ne fonctionne plus et
l'article risque de rester sans relecteur sans que personne ne s'en aperçoive. Cette relance automatique
prévient l'équipe éditoriale qu'une invitation a expiré, afin qu'elle invite de nouveau le relecteur ou
quelqu'un d'autre.

Elle complète la relance « Invitation de relecteur sans réponse », envoyée **au relecteur** avant
l'expiration de son invitation. La relance « Invitation de relecteur expirée » est envoyée **après**
l'expiration, et **jamais au relecteur**, car son lien d'invitation n'est plus valable.

## Activer la relance

Menu *Mails > Relances automatiques*, bouton d'ajout d'une relance :

| Champ        | Valeur                                                                                       |
|--------------|----------------------------------------------------------------------------------------------|
| Type         | « Invitation de relecteur expirée »                                                          |
| Destinataire | rédacteur (rédacteurs assignés à l'article), rédacteur en chef ou secrétaire de rédaction     |
| Délai        | nombre de jours après la date d'expiration de l'invitation (au minimum 1 jour, au plus 90)    |
| Répétition   | facultatif : quotidienne, hebdomadaire, toutes les deux semaines ou mensuelle (tous les 31 jours) ; « jamais » = une seule relance |

Une relance ne vise qu'un seul rôle. Pour prévenir à la fois les rédacteurs assignés et les rédacteurs en chef,
par exemple, créez deux relances, une par rôle.

Le délai est d'au moins 1 jour : le jour de sa date d'expiration, une invitation n'est pas encore expirée.
Il ne doit pas dépasser 90 jours : la relance s'arrête 90 jours après l'expiration, ce jour-là compris (voir
ci-dessous) ; un délai plus long ne déclencherait jamais de relance.

Dans la liste des relances, le libellé le rappelle :

- avec une répétition : « (5 jours | répétition : hebdomadaire, 90 jours au plus après l'expiration) » ;
- avec un délai de plus de 90 jours : « (91 jours | répétition : jamais | aucune relance envoyée : délai de
  plus de 90 jours) ».

## Quand la relance est envoyée

Une invitation est concernée quand elle a expiré **sans réponse** : le relecteur ne l'a ni acceptée ni déclinée,
et l'équipe éditoriale ne l'a pas annulée. L'article doit être **soumis**, **en attente de relecture**, **en
cours de relecture** ou **relu** (voir [Article déjà relu](#article-déjà-relu)).

- **Première relance** : *délai* jours après la date d'expiration.
- **Relances suivantes** (si une répétition est définie) : tous les *n* jours après la première, jusqu'à ce que
  l'équipe éditoriale agisse sur l'invitation expirée, et **au plus 90 jours après la date d'expiration**.

Exemple : invitation expirée le 10 mars, délai 2 jours, répétition hebdomadaire : relances le 12 mars, le
19 mars, le 26 mars… jusqu'à ce qu'une condition d'arrêt soit remplie. La limite des 90 jours tombe le 8 juin :
la dernière relance possible part le 4 juin.

Le statut de l'article et la limite des 90 jours sont vérifiés le jour de chaque envoi.

Une invitation expirée depuis plus de 90 jours n'est jamais relancée : une revue qui active la relance ne reçoit
pas de courriel pour ses anciennes invitations expirées.

## Quand la relance s'arrête

La relance s'arrête dès que l'équipe éditoriale agit sur l'invitation expirée, avec l'une des actions du menu ⋮
du relecteur, sur la page de gestion de l'article :

| Action                                            | Effet                                       |
|---------------------------------------------------|---------------------------------------------|
| « Réinviter ce relecteur »                        | le relecteur reçoit une nouvelle invitation |
| « Retirer ce relecteur »                          | l'invitation expirée est annulée            |
| « Accepter l'invitation à la place du relecteur » | l'invitation expirée est acceptée           |

Inviter **un autre** relecteur n'arrête pas la relance, que ce soit avant ou après l'expiration : il peut s'agir
d'un relecteur supplémentaire comme d'un remplaçant, et seule l'équipe éditoriale le sait. S'il remplace le
relecteur dont l'invitation a expiré, retirez ce dernier.

Quand le relecteur a été réinvité, son ancienne invitation expirée reste affichée sur la page de l'article,
mais son menu ne propose plus « Réinviter ce relecteur », « Accepter l'invitation à la place du relecteur » ni
« Retirer ce relecteur » : ces actions se font sur la nouvelle invitation. Retirer le relecteur depuis
l'ancienne invitation annulerait la nouvelle invitation ou la relecture ; ce retrait est refusé.

La relance s'arrête aussi :

- **90 jours après la date d'expiration**, même si l'équipe éditoriale n'a pas agi ;
- quand l'article n'est plus soumis, en attente de relecture, en cours de relecture ou relu : par exemple
  publié, refusé, abandonné, obsolète, supprimé, accepté (ou dans un statut d'acceptation), en attente de
  modifications (mineures ou majeures) ou en attente de la décision de l'éditeur après une réponse de l'auteur
  sans modification.

### Article déjà relu

Quand l'article est au statut « relu » (il a assez de rapports), l'équipe éditoriale reçoit **seulement la
première relance**, pour savoir quelle invitation a expiré, mais pas les répétitions : il n'est plus
nécessaire d'inviter quelqu'un d'autre.

Un article est « relu » quand le nombre de rapports terminés atteint le nombre minimum de relecteurs défini
dans les paramètres de la revue, ou, si ce nombre n'est pas défini, quand tous les rapports attendus sont
terminés.

## Qui reçoit la relance

Selon le destinataire choisi pour la relance :

- **Rédacteur** : les rédacteurs assignés à l'article.
- **Rédacteur en chef** ou **secrétaire de rédaction** : tous les rédacteurs en chef (ou secrétaires) de la
  revue, **sauf** :
  - l'auteur et les co-auteurs de l'article ;
  - si les conflits d'intérêts sont activés dans la revue, les personnes qui n'ont pas déclaré « pas de
    conflit » pour l'article.

Les rédacteurs assignés ne sont pas filtrés : c'est l'équipe éditoriale qui les a assignés à l'article.

Le relecteur dont l'invitation a expiré n'est **pas** exclu : s'il a aussi un rôle visé par la relance, il la
reçoit dans ce rôle.

Une personne qui a plusieurs rôles (par exemple rédacteur assigné et rédacteur en chef) ne reçoit la relance
**qu'une seule fois** par invitation expirée le même jour, même si plusieurs relances (une par rôle) sont
configurées. Elle la reçoit dans le premier de ses rôles, dans cet ordre : rédacteur assigné, rédacteur en chef,
secrétaire. En revanche, si la revue a créé deux relances de ce type pour le même rôle, les deux partent.

### Relecteur temporaire

Un relecteur invité sans compte (relecteur temporaire) est traité comme les autres : l'équipe éditoriale
reçoit la relance quand son invitation expire.

Si la fiche de ce relecteur temporaire a été supprimée de la base (cas théorique : l'application ne la supprime
jamais), la relance part quand même aux destinataires prévus, avec « Relecteur inconnu » et « adresse
inconnue » à la place de son nom et de son adresse : l'équipe éditoriale doit toujours inviter quelqu'un
d'autre.

## Contenu du courriel

Le courriel indique :

- le nom et l'adresse e-mail du relecteur invité ;
- la date d'invitation et la date d'expiration ;
- le numéro, le titre de l'article et le nom de la revue ;
- un lien vers la page de gestion de l'article, pour inviter un nouveau relecteur si nécessaire.

Il ne contient pas le lien d'invitation du relecteur, qui n'est plus valable.

## Personnaliser le courriel

Le template est commun aux trois rôles : « Invitation de relecteur expirée (copie destinée au comité
éditorial) » (`reminder_expired_reviewer_invitation_editor_version`), dans le menu *Mails > Templates*,
groupe « Relances automatiques ». Le texte de chaque relance peut aussi être modifié depuis le formulaire de la
relance.

Principaux tags disponibles : `%%REVIEWER_FULLNAME%%`, `%%REVIEWER_EMAIL%%`, `%%INVITATION_DATE%%`,
`%%EXPIRATION_DATE%%`, `%%ARTICLE_ID%%`, `%%ARTICLE_TITLE%%`, `%%PAPER_URL%%`, `%%RECIPIENT_SCREEN_NAME%%`,
`%%RECIPIENT_EMAIL%%`.

## Questions fréquentes

### Quand les relances pour une invitation expirée s'arrêtent-elles ?

Dès que l'un de ces cas se produit :

- **L'équipe éditoriale agit sur l'invitation expirée** (menu ⋮ du relecteur) : elle **réinvite** le relecteur,
  le **retire** (son invitation est annulée) ou **accepte l'invitation à sa place**. Inviter un autre relecteur
  n'arrête pas les relances : s'il remplace celui dont l'invitation a expiré, retirez ce dernier.
- **Une relecture est saisie pour le compte du relecteur** dont l'invitation a expiré.
- **90 jours se sont écoulés depuis la date d'expiration.**
- **L'article n'est plus soumis, en attente de relecture, en cours de relecture ou relu** : par exemple en
  attente de révision (mineure ou majeure), en attente des réponses de l'auteur, version temporaire, accepté et
  les statuts qui suivent (préparation de copie, prêt à publier…), refusé, publié, abandonné, supprimé, remplacé
  par une nouvelle version.
- **L'article est relu** : voir [Les relances continuent-elles si l'article est déjà relu ?](#les-relances-continuent-elles-si-larticle-est-déjà-relu-).

### Combien de relances sont envoyées ?

- La première part le nombre de jours configuré après la date d'expiration, avec un minimum d'un jour : le
  jour même de l'expiration, l'invitation n'est pas encore considérée comme expirée.
- Les suivantes partent à la fréquence de la répétition si elle est configurée (quotidienne, hebdomadaire,
  toutes les deux semaines ou mensuelle, c'est-à-dire tous les 31 jours et non le même jour de chaque mois),
  jusqu'à ce qu'un cas d'arrêt se produise, et au plus 90 jours après la date d'expiration.
- Sans répétition, une seule relance est envoyée.
- Avec un délai de plus de 90 jours, aucune relance n'est envoyée ; la liste des relances l'indique.

Exemple : invitation expirée le 10 mars, délai 2 jours, répétition hebdomadaire : relances le 12 mars, le
19 mars, le 26 mars… et au plus tard le 4 juin (la limite des 90 jours tombe le 8 juin).

### Les relances continuent-elles si l'article est déjà relu ?

Non. Un article relu a déjà reçu assez de rapports. Seule la première relance part, pour signaler que
l'invitation a expiré ; aucune autre n'est envoyée ensuite. Si l'article passe à « relu » après la première
relance, les répétitions s'arrêtent. C'est pourquoi le courriel dit « **Si nécessaire**,
veuillez vous connecter… afin d'inviter un nouveau relecteur ».

### Qui reçoit la relance ?

Les rédacteurs assignés à l'article, les rédacteurs en chef ou les secrétaires de rédaction, selon le
destinataire choisi dans chaque relance. Ces trois rôles ne la reçoivent pas automatiquement : pour prévenir
les trois, la revue crée trois relances de ce type, une par rôle. Les trois rôles partagent le même modèle de
courriel.

- Le relecteur ne la reçoit jamais en tant que relecteur, puisque son lien d'invitation n'est plus valable.
  S'il a aussi un rôle visé par une relance (rédacteur assigné, rédacteur en chef ou secrétaire), il la reçoit
  dans ce rôle.
- Pour les rédacteurs en chef et les secrétaires, sont exclus l'auteur et les co-auteurs et, si les conflits
  d'intérêts sont activés, les personnes qui n'ont pas déclaré « pas de conflit » pour l'article.
- Les rédacteurs assignés ne sont pas filtrés : c'est l'équipe éditoriale qui les a assignés à l'article.
- Une personne qui a plusieurs de ces rôles ne reçoit qu'un seul courriel par invitation expirée le même jour,
  dans le premier de ses rôles (rédacteur assigné, puis rédacteur en chef, puis secrétaire). Si la revue a créé
  deux relances de ce type pour le même rôle, les deux partent.
- Si le relecteur n'existe plus (relecteur temporaire dont la fiche a été supprimée de la base, cas
  théorique), la relance part quand même aux destinataires prévus, avec « Relecteur inconnu » et « adresse
  inconnue ».

### Un rédacteur en chef invité comme relecteur reçoit-il la relance sur sa propre invitation expirée ?

**Oui**, dans chacun de ses rôles éditoriaux concernés par la relance : rédacteur assigné à l'article,
rédacteur en chef ou secrétaire. Comme toute personne qui a plusieurs rôles, il ne reçoit qu'un seul courriel
par invitation expirée.

Son invitation a expiré : on ne lui demande plus rien en tant que relecteur. En tant que membre de l'équipe
éditoriale, il fait partie de ceux qui doivent décider de la suite (le réinviter, le retirer ou inviter
quelqu'un d'autre).

Exemple avec Paul, rédacteur en chef :

| Invitation expirée          | Paul reçoit la relance ?           |
|-----------------------------|------------------------------------|
| Celle de Marie (relectrice) | oui, en tant que rédacteur en chef |
| Celle de Paul lui-même      | oui, en tant que rédacteur en chef |

Les autres relances qui concernent un relecteur (« invitation sans réponse », « date de relecture dépassée »)
écartent toujours le relecteur concerné de la copie des rédacteurs en chef et des secrétaires : on lui demande
encore d'agir en tant que relecteur.

### La relance a-t-elle un rapport avec le lien (token) d'invitation ?

Non. La relance n'est pas envoyée au relecteur et ne contient pas son lien d'invitation : ce lien n'est plus
valable (le relecteur qui l'ouvre voit « Cette invitation a expiré. »). Le courriel contient le lien vers la
page de gestion de l'article, où l'équipe éditoriale peut réinviter le relecteur, le retirer ou accepter
l'invitation à sa place. Une réinvitation envoie au relecteur une nouvelle invitation, avec un nouveau lien.

### Une revue qui active la relance reçoit-elle des courriels pour toutes ses anciennes invitations expirées ?

Non. Une invitation n'est relancée que pendant **90 jours après sa date d'expiration**, le 90ᵉ jour compris.
Par exemple, avec un délai de 30 jours, une invitation est relancée 30 jours après l'expiration ; avec un délai
de 90 jours, 90 jours après ; jamais à 91 jours ni un an après. Une invitation expirée en 2021 n'est pas
relancée.

### Quels articles sont concernés ?

Seuls les articles qui peuvent encore avoir besoin de relecteurs :

| Statut de l'article                           | Relances                                  |
|-----------------------------------------------|-------------------------------------------|
| Soumis, en attente de relecture, en cours de relecture | première relance et répétitions  |
| Relu                                          | première relance seulement                |
| Tous les autres statuts                       | aucune                                    |

