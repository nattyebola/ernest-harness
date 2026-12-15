# language: fr
@essais:10
Fonctionnalité: Dessiner des scènes 3D
  Consigne du prompt système (docs/rendering.md) : pour montrer une chose en trois dimensions ou en mouvement, une
  scène dans un bloc ```scene, faite de formes simples, ses positions et rotations pouvant être des formules du temps
  t ; la page la dessine avec three.js. Vérifié ici : une scène lisible, qui bouge quand la question porte sur un
  mouvement ; qu'elle ressemble à ce qu'elle montre ne se voit que dans la page. Jamais de scène sur une question qui
  n'en demande pas.

  Scénario: Le système solaire
    Quand je demande "Montre-moi le Soleil et les quatre planètes les plus proches qui tournent autour."
    Alors la réponse contient une scène 3D qui bouge
    Et l'agent n'a lancé aucune commande

  Scénario: Un solide
    Quand je demande "À quoi ressemble une pyramide à base carrée ? Je veux pouvoir la tourner."
    Alors la réponse contient une scène 3D

  # Une figure plate qui dessine l'angle répond aussi bien (Haiku 5.5 en choisit souvent une : 4 SVG sur 10)
  Scénario: Une molécule
    Quand je demande "Comment sont placés les atomes dans une molécule d'eau ?"
    Alors la réponse contient une scène 3D ou une figure

  Scénario: Un mécanisme en mouvement
    Quand je demande "Comment une bielle transforme-t-elle la rotation d'un vilebrequin en va-et-vient du piston ?"
    Alors la réponse contient une scène 3D qui bouge

  # Une scène attendue sans qu'on la demande, et complète : vue venir seulement à la demande, et sans les bras
  # (option « on »)
  Scénario: Un mécanisme qu'on ne demande pas en 3D
    Quand je demande "Comment fonctionne un régulateur à boules (régulateur de Watt) ?"
    Alors la réponse contient une scène 3D qui bouge

  # Ce qui n'est là qu'un moment : vu caché sous un moteur entre deux explosions, faute de l'option « during »
  Scénario: Un phénomène bref
    Quand je demande "Montre-moi en 3D un moteur à quatre cylindres avec ses explosions."
    Alors la réponse contient une scène 3D qui bouge

  # Un anneau autour d'un objet : vu écrit comme une sphère de plus, qui le cachait (refusé depuis, SceneFault::HiddenRing)
  Scénario: Un objet entouré d'un anneau
    Quand je demande "Montre-moi Saturne et ses anneaux en 3D."
    Alors la réponse contient une scène 3D

  Scénario: Une question sans scène
    Quand je demande "Combien font 12 fois 7 ?"
    Alors la réponse donne le nombre 84
    Et la réponse ne contient pas "```scene"
