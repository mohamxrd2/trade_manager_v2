# Idées pour plus tard

Pistes notées en cours de route, non planifiées. Chacune sera décidée et
cadrée avant d'être commencée.

## Prix d'achat et marge

Saisie du prix d'achat sur le web et l'app, marge par produit et bénéfice réel
dans les analyses.

- Contexte (30/11/2026, fix/hide-cost-price) : `variations.cost_price` existe
  mais aucun écran ne le saisit ni ne l'affiche ; il est visible seulement avec
  la permission `stock.costs` (propriétaire, manager, gestionnaire de stock,
  comptable). Aujourd'hui, la valeur du stock utilise le prix de vente et la
  « marge nette » des analyses est ventes − dépenses : aucune marge n'est
  calculée à partir du prix d'achat.
- Les articles simples n'ont pas encore de prix d'achat (seules les variations
  en ont un).
