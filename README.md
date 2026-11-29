# Emploi du temps — fichiers à intégrer

## Où placer chaque fichier
- `app/Http/Controllers/EmploiController.php` → remplace ton contrôleur existant
- `resources/views/emploi/board.blade.php` → nouvelle vue "board" (style Skolaris)
- `resources/js/emploi_board.js` → JS de la vue board
- `resources/js/emploi.js` → JS de l'ancienne vue (drag & drop, un enseignant à la fois) — garde-le si tu utilises encore index3/index1
- `routes/web_emploi_snippet.php` → routes à copier dans ton `routes/web.php`

## Étapes
1. Copie chaque fichier à l'endroit indiqué ci-dessus (adapte les chemins à ton projet Laravel).
2. Ajoute les routes de `web_emploi_snippet.php` dans `routes/web.php`.
3. Vérifie que `resources/views/layouts/app.blade.php` contient bien dans le `<head>` :
   `<meta name="csrf-token" content="{{ csrf_token() }}">`
4. Lance `npm run build` (ou `npm run dev`) pour que Vite compile `emploi_board.js` / `emploi.js`.
5. Va sur `/emploi/board` pour voir la nouvelle vue.

## Notes
- Le style "Skolaris" est une interprétation générale (ERP scolaire, sidebar bleu marine + accents bleus) —
  je n'ai pas trouvé de capture d'écran fiable du vrai produit pour copier son design exact.
- `salle` est maintenant collecté dans le formulaire d'ajout de séance.
- Pas encore de détection de conflit (même salle/classe/groupe déjà pris à ce créneau) — dis-moi si tu veux
  que je l'ajoute.
