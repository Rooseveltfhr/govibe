# Propositions de thèmes

- `marine.css` — Marine & blanc (recommandé)
- `blanc.css` — Blanc & bleu (très sobre)
- `noir.css` — Noir, blanc & rouge

Flyer : `data-palette="marine|blanc|noir|classic"` sur `<body>` de `mouvman/index.html`.
Pour appliquer un thème : ajouter `<link rel="stylesheet" href="{{b}}assets/css/themes/<nom>.css">` dans `partials/head.html`, copier le fichier dans `assets/css/themes/`, puis `node tools/sync-chrome.mjs`.
