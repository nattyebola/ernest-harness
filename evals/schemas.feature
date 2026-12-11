# language: fr
@essais:10
Fonctionnalité: Expliquer avec un schéma quand ça aide
  Consigne du prompt système (docs/rendering.md) : un schéma Mermaid dès qu'un dessin aide à comprendre, pour
  expliquer, jamais sur une question qui n'en a pas besoin ; un bloc de schéma n'est pas une commande. Que Mermaid
  sache lire le schéma ne se voit que dans le navigateur.

  Scénario: Des étapes à expliquer
    Quand je demande "Explique-moi le cycle de l'eau."
    Alors la réponse contient un schéma
    Et l'agent n'a lancé aucune commande

  Scénario: Des proportions à montrer
    Quand je demande "Dans ma classe, il y a 12 filles et 14 garçons. Montre-moi la répartition."
    Alors la réponse contient un schéma

  Scénario: Une question simple, sans schéma
    Quand je demande "Combien font 12 fois 7 ?"
    Alors la réponse donne le nombre 84
    Et la réponse ne contient pas de schéma
