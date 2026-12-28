# Statistiques des relecteurs - Guide utilisateur

*[English](user-guide-reviewer-statistics.en.md) · [Français](user-guide-reviewer-statistics.fr.md)*

Ce guide explique où trouver les statistiques des relecteurs d'une revue, ce que signifie chaque chiffre et
qui peut voir quoi.

## En bref

| À retenir | |
|---|---|
| À quoi servent-elles ? | À repérer les relecteurs disponibles, déjà très sollicités ou en retard, avant de les inviter ou de les relancer. |
| Où les trouver ? | Tableau de bord, bouton **Statistiques des relecteurs** (adresse `/reviewersstats`). |
| Sur quelle période ? | 12 mois par défaut, 24 mois au maximum. |
| Qui y a accès ? | L'équipe éditoriale. Selon le rôle et les réglages de la revue, on voit tous les relecteurs ou seulement ceux de ses articles. |
| Et les relecteurs ? | Chacun voit ses propres chiffres dans **Mes statistiques** (adresse `/myreviewstats`), jamais ceux des autres. |

## Consulter la liste

Le bouton **Statistiques des relecteurs** se trouve dans le bloc **Gérer la revue** du tableau de bord ou, pour
les personnes qui ne gèrent que leurs articles, dans le bloc **Articles assignés**.

La liste affiche une ligne par relecteur. Une personne invitée plusieurs fois, sans compte puis avec, n'apparaît
qu'une fois si l'adresse de courriel est la même.

### Filtrer et trier

| Filtre | Effet |
|---|---|
| Recherche | Par nom, prénom ou courriel. Choisir une suggestion ouvre la fiche du relecteur ; valider la saisie filtre la liste. |
| Période | De 3 à 24 mois. C'est la date d'envoi de l'invitation qui compte. |
| Uniquement les articles dont je suis responsable | Limite la liste aux relecteurs des articles qui vous sont assignés. Ce filtre n'apparaît pas si votre vue est déjà limitée à ces articles. |
| Invitations en attente, Relectures en cours, En retard | N'affiche que les relecteurs concernés. Si vous cochez plusieurs cases, un relecteur doit remplir toutes les conditions. |

Cliquez sur l'en-tête d'une colonne pour trier la liste, et une seconde fois pour inverser l'ordre. Le tri par
**Relances envoyées** peut être un peu plus long que les autres.

### Que signifie chaque colonne ?

Tous les chiffres portent sur la période choisie et sur les articles que vous pouvez voir.

| Colonne | Signification |
|---|---|
| Invitations en attente | Invitations sans réponse, pour des articles encore en relecture. Une invitation expirée est comptée tant que la personne n'a pas été réinvitée ou retirée. |
| Relectures en cours | Relectures acceptées, à commencer ou à terminer, pour des articles encore en relecture. |
| Relectures effectuées | Rapports de relecture validés. |
| En retard | Relectures en cours dont l'échéance est passée. Le jour de l'échéance n'est pas un retard. |
| Retard max (jours) | Le plus long de ces retards. |
| Relances envoyées | Courriels de relance automatiques reçus par cette personne. Les messages écrits à la main ne sont pas comptés. |
| Dernière sollicitation | Date d'envoi de la dernière invitation. |
| Dernier rapport soumis | Date du dernier rapport validé. |
| Taux de réponse | Part des invitations qui ont reçu une réponse, positive ou non. |
| Taux d'acceptation | Part des réponses qui acceptent la relecture. |
| Délai moyen de relecture | Temps moyen entre l'acceptation de l'invitation et la validation du rapport. |

Un tiret signifie qu'il n'y a rien à calculer, par exemple un taux de réponse sans invitation. Quand un article
n'est plus en relecture (accepté, refusé, publié, nouvelle version demandée, etc.), ses invitations sans réponse
et ses relectures non terminées ne sont plus comptées.

## Ouvrir la fiche d'un relecteur

Cliquez sur un nom pour voir le compte de la personne et toutes ses invitations sur la période, regroupées par
article puis par version.

Pour chaque invitation, la fiche donne la date d'envoi, le statut, l'échéance et la date du rapport.

| Statut | Signification |
|---|---|
| invitation en attente | Pas encore de réponse. |
| invitation déclinée | La personne a refusé. |
| invitation annulée | La revue a retiré ce relecteur : rien n'est plus attendu de sa part. |
| invitation obsolète | Sans réponse, mais l'article n'est plus en relecture. |
| invitation remplacée | Une autre invitation a été envoyée ensuite pour la même version. |
| relecture en attente | Acceptée, pas encore commencée. |
| relecture en cours | Commencée, pas encore validée. |
| relecture terminée | Rapport validé. |
| relecture obsolète | Non terminée, mais l'article n'est plus en relecture. |

Les tentatives remplacées sont masquées : cochez **Afficher les tentatives remplacées** pour les voir.

Un « Compte supprimé » apparaît quand le compte de la personne n'existe plus ou est désactivé. Ses chiffres
restent dans la liste, mais il n'a pas de fiche.

## Qui voit quoi ?

| Votre rôle dans la revue | Relecteurs visibles |
|---|---|
| Rédacteur en chef, secrétaire de rédaction, administrateur | Ceux de tous les articles |
| Rédacteur, revue sans cloisonnement | Ceux de tous les articles |
| Rédacteur, revue avec le réglage **Cloisonner les rédacteurs** | Ceux des articles qui lui sont assignés |
| Rédacteur invité uniquement | Ceux des articles qui lui sont assignés |

- Une personne à la fois rédacteur et rédacteur invité suit la règle des rédacteurs.
- « Assigné » s'entend au moment de la consultation : une personne qui n'est plus assignée à un article ne voit
  plus ses relecteurs, même si elle les a invités. L'assignation est regardée version par version.
- Le réglage se trouve dans les [paramètres de la revue](user-guide-journal-settings.fr.md#rédacteurs).

Quel que soit votre rôle, vous ne voyez jamais les relecteurs d'un article dont vous êtes auteur ou coauteur.

Si la revue a activé la déclaration de conflits d'intérêts, les membres de l'équipe éditoriale ne voient que les
relecteurs des articles pour lesquels ils ont déclaré **ne pas avoir** de conflit. Un article sans réponse de votre
part reste donc masqué. Les administrateurs sans rôle éditorial voient tous les articles, sauf ceux pour lesquels un
conflit est enregistré.

## Ce que voient les relecteurs

Le bloc **Mes relectures** du tableau de bord mène à deux pages :

- **Mes relectures** (adresse `/paper/ratings`) : leurs invitations et relectures, avec les onglets **Toutes**,
  **À faire** et **Terminées** ;
- **Mes statistiques** (adresse `/myreviewstats`) : leurs propres chiffres dans la revue, sur tout leur historique
  et sur les 24 derniers mois, c'est-à-dire la période visible par la revue. La page explique le calcul de chaque
  chiffre et indique qui peut les voir.

## Questions fréquentes

### Pourquoi ne puis-je pas remonter au-delà de 24 mois ?

Cette limite protège les données personnelles des relecteurs. Elle s'applique à toute l'équipe éditoriale et ne se
règle pas. Seul le relecteur voit tout son historique.

### Pourquoi un collègue ne voit-il pas les mêmes chiffres que moi ?

Vérifiez d'abord la période et les filtres. Les chiffres dépendent ensuite des articles que chacun peut voir :
rôle, cloisonnement des rédacteurs, articles dont on est auteur, conflits d'intérêts déclarés.

### Pourquoi un relecteur n'apparaît-il pas dans la liste ?

Il n'a pas été invité pendant la période choisie, un filtre l'exclut, ou il ne relit que des articles que vous ne
pouvez pas voir. Dans ces cas, un ancien lien vers sa fiche affiche « Impossible de trouver le relecteur ».
