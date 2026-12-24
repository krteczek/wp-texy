# Spike: zdroj v post_content_filtered

Větev `spike/post-content-filtered` z main @ 76ad636. Cíl: ověřit tři
rizika přechodu, ne hotová implementace.

## Návrh

- Texy zdroj v `post_content_filtered`, bezpečné HTML (render prohnaný
  přes `wp_kses_post()`) v `post_content`.
- Dokud plugin běží, `the_content` renderuje ze zdroje podle aktuální
  politiky; `post_content` je záložní kopie pro deaktivaci, RSS,
  vyhledávání a cizí pluginy.
- Classic editor načítá zdroj přes `the_editor_content`.
- REST `content.raw` vrací bezpečné HTML, zdroj je vlastní pole
  `texy_source` (spike: `rest_prepare_{type}`; produkčně
  `register_rest_field` s `edit_posts` oprávněním pro čtení zdroje).
- Revize nesou zdroj přes `_wp_post_revision_fields`.

## Co odpadne

Deactivation guard, varování při deaktivaci, index hashů cizího
`the_content` a většina KSES bypass plochy. Výjimka z KSES zůstává pro
`content_filtered_save_pre`, ale chyba tam poškodí jen zdroj, ne XSS.

## Otevřené

- Segmenty `<!--more-->`/`<!--nextpage-->`: spike renderuje celý zdroj,
  dělení segmentů ze zdroje není prokázané.
- Úpravy zvenčí: změna jen `post_content` (REST/cizí plugin) se rozejde
  se zdrojem. Návrh: hash zdroje v meta, při nesouladu má přednost zdroj
  a HTML se přepočítá; vědomá externí úprava HTML se tak přepíše.
  Rozhodnutí pro Petra.
- Migrace: `wp texy migrate-filtered [--apply]` kostra v Cli.php,
  produkčně přes ověřenou save cestu vč. snapshotu.
- Excerpt, cache fingerprint a SourceHashIndex se musí přepojit na
  zdroj z filtered pole.
