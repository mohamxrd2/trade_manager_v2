# Idées pour plus tard

Pistes notées en cours de route, non planifiées. Chacune sera décidée et
cadrée avant d'être commencée.

## Avant la bêta

### Donner une opération aux anciennes transactions (production)

En production, 1 808 transactions d'avant le 26/10/2026 n'ont pas d'opération
(`operation_id` nul). Pour elles, web et app ne peuvent ni les supprimer (les
deux appellent `DELETE /operations/{id}` → 404), ni réimprimer le ticket, ni
les retrouver par code de vente. Affichage, détail, analyses et export
fonctionnent déjà.

- Lancer `php artisan operations:backfill --force` en production, **depuis
  l'hébergeur** (jamais depuis un poste local : CLAUDE.md, règle 5).
- Avant : sauvegarde Neon, puis `php artisan operations:backfill` sans
  `--force` (dry-run, tout est annulé à la fin) et vérifier son rapport.
- Pas de changement de code : la commande existe et est idempotente (ne traite
  que `operation_id IS NULL`).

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
