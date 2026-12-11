# Audit architektury WP Texy!

- **Stav:** platný audit k WP Texy! 0.0.3
- **Datum:** 2026-12-07 (audit), 2026-12-11 (opravy po review)
**Ověřeno proti:** `8f1ff61` + necommitnuté změny (`texy.php`, `docs/`)
**Knihovna:** `texy/texy` 4.0.1 (`vendor/texy/texy`)
**Vztah k dokumentu:** doplňuje a opravuje `docs/ARCHITECTURE.md`; kde se rozcházejí, platí tento soubor, dokud se nerozhodne jinak

---

## 1. Metoda

Prošel jsem všechny soubory pluginu (mimo `vendor/`), `git log`/`git status` a API Texy 4 v `vendor/texy/texy/src/`. Každé tvrzení níže je označené:

- **✅ ověřeno v kódu**
- **❌ v kódu není**
- **⚠️ částečně / jinak, než dokument říká**

---

## 2. Tabulka: §15 „Aktuální stav implementace" vs. realita

| Tvrzení v ARCHITECTURE.md §15 | Realita |
| --- | --- |
| Základní struktura pluginu | ✅ `texy.php`, `src/Plugin.php`, `src/Compat/Requirements.php`, `src/WpToTexyConfigTranslator.php` |
| Kontrola PHP a dostupnosti Texy | ✅ `src/Compat/Requirements.php` |
| Veřejná akce `wp-texy/loaded` | ✅ `src/Plugin.php:56` |
| Veřejný filtr `wp-texy/render` | ❌ nikde v kódu není |
| Překladač WordPress konfigurace | ✅ `src/WpToTexyConfigTranslator.php` |
| Registry bezpečnostních profilů | ❌ neexistuje |
| `config/grants.php` | ❌ neexistuje (ani `config/`) |
| Vytváření Texy instancí přes Factory | ❌ neexistuje |
| Příznak Texy obsahu `_wp_texy` | ❌ nikde se nezapisuje ani nečte |
| Zpracování přes `the_content` | ❌ neexistuje |
| Administrační metabox | ❌ neexistuje |
| Pozastavení `wpautop`/`wptexturize` | ❌ neexistuje |

**Závěr:** jediné hotové části jsou struktura, requirements, `wp-texy/loaded` a translator. Zbytek §15 je plán, ne stav. Doporučuji §15 přepsat na „Hotovo / Navrženo" — podle „hotovo" se jinak plánuje a testuje.

---

## 3. Další nepřesnosti v ARCHITECTURE.md

| Místo | Co dokument říká | Co je správně |
| --- | --- | --- |
| §4.1 | „Oprávnění je definováno v `config/grants.php`, rozšiřitelné filtrem `wp-texy/grants`" | Soubor neexistuje. Návrh: `src/Config/grants.php` jako návratová hodnota funkce, ne globální include. Filtr pojmenovat `wp_texy_grants` (WP konvence). |
| §7 | Veřejné API = filtr `apply_filters('wp-texy/render', …)` | Filtr jako API je nevhodný: je to řetěz transformací, nelze zaručit jedno zpracování, špatně se verzuje. Návrh: funkce `wp_texy_render()`, filtr jen pro politiku (`wp_texy_policy`). |
| §8 | REST endpoint bude součástí WP Texy! | Transport patří editoru (WP Texyla). WP Texy! má dodat **renderovací API a politiku**, ne HTTP endpoint. Důvod: endpoint bez editoru nemá kdo zavolat a WP Texy! musí být funkční bez Texyly (§1 to sám vyžaduje). |
| §11 | Gutenberg vyřeší WP Texyla | Integrita zdroje je odpovědnost WP Texy!: blok editor umí Texy text přepsat na bloky ještě před uložením. WP Texy! musí editory vypnout sám (viz D7). |
| §6.1 | Příznak `_wp_texy` u příspěvku | V rozporu s vypínáním editorů: vypnutí Gutenbergu/TinyMCE jde per post type, ne per příspěvek. Pro MVP doporučuji režim per post type + příznak jako důsledek, ne jako vstup (viz D7, O2). |

---

## 4. Rozhodnutí

### D1 — Profily vycházejí z WordPressu

WordPress **už politiku má**, ale jen pro HTML a identity, ne pro Texy syntaxi:

| Co WP dá | Kde |
| --- | --- |
| `current_user_can('unfiltered_html')` / `user_can($user, …)` | oprávnění autora |
| `wp_kses_allowed_html($context)` | seznam povolených tagů a atributů podle kontextu (`post`, `comment`, …) |
| role a capability (`edit_posts`, `manage_options`, …) | identita a úroveň |
| filtr `wp_kses_allowed_html` | zásahy jiných pluginů do whitelistu |

Z toho odvodíme **tři základní profily**:

| Profil | Kdo | HTML (HtmlPolicy) | URL (UrlPolicy) |
| --- | --- | --- | --- |
| `guest` | nepřihlášený / komentář | žádné nebo `comment` kses | http/https/mailto |
| `author` | `edit_posts`, bez `unfiltered_html` | překlad `wp_kses_allowed_html($context)` | http/https/mailto |
| `trusted` | `unfiltered_html` | `allowedTags = true` | http/https/mailto/ftp |

`allowedClasses` a `allowedStyles` se nastavují **explicitně** (u `guest`/`author` na `false`), protože Texy je má defaultně `true` (`vendor/texy/texy/src/HtmlPolicy.php:27,30`).

**Co WordPress nedá:** mapování capability → povolená Texy syntaxe. To je náš config (`grants`), ne vynález WP. Formát: `capability => [syntaxe…]`, sjednocení s `wp_texy_grants` filtrem.

### D2 — Konvence pojmenování

- funkce: `wp_texy_*` (`wp_texy_render`, `wp_texy_policy`)
- hooky: `wp_texy_*` (podtržítka, ne slash)
- třídy: `WpTexy\*`
- konstanty: `WP_TEXY_*`
- options/meta: `wp_texy_*` / `_wp_texy_*`

`wp-texy/loaded` se mění na `wp_texy_loaded` (nebo zdůvodnit výjimku). Do vydání 1.0 je to zdarma.

### D3 — Veřejné API je funkce, ne filtr

```php
$html = wp_texy_render(string $source, array $context = []): string;
$policy = wp_texy_policy(array $context = []): WpTexy\Policy;
```

`context`: `author_id`, `context` (`post`/`comment`/`feed`), `locale`.
Filtr `wp_texy_policy` slouží jen k úpravě politiky (a musí umět jen **zúžit**, ne rozšířit — vynutit ve validaci).

### D4 — KSES: pro Texy příspěvky vypnout, výstup dočistit

Dnes: `wp_filter_post_kses` na `content_save_pre` očistí HTML **při uložení** a do DB jde očištěné HTML.
S Texy: do DB jde **zdroj** a čistí se až při renderu.

Proč kses vypnout: nezná Texy kontext. Ukázka kódu `/---php echo "<script>"; \---` je pro kses jen text s HTML a ořeže ho → **ztráta dat**. Proto:

1. Pro příspěvky v Texy režimu odstranit `wp_filter_post_kses` z `content_save_pre` (cíleně, ne globálně).
2. Zdroj uložit beze změny.
3. Při renderu: Texy `HtmlPolicy` + `UrlPolicy` (vždy).
4. Pro `guest`/`author` navíc `wp_kses($html, wp_kses_allowed_html($context))` jako druhá pojistka; pro `trusted` ne.

**Cena, kterou je potřeba přiznat:** pluginy čtou `post_content` i mimo `the_content` (exporty, AMP, page buildery, vyhledávání) a dostanou surový Texy text. To je stejné jako u Markdown pluginů a patří to do dokumentace jako vědomé rozhodnutí.

### D5 — Renderovací pipeline

- `the_content` priorita **9** (před `wpautop`, `wptexturize`, `wp_filter_content_tags` na 10 a `do_shortcode` na 11).
- Pro Texy příspěvek: dočasně odpojit `wpautop` a `wptexturize`, převést Texy → HTML, filtry vrátit.
- `wp_filter_content_tags` (10) a `do_shortcode` (11) nechat běžet nad výsledným HTML.
- Na chybě: vrátit `esc_html($source)` (nikdy ne surové HTML), zalogovat.
- Stejná politika pro náhled i publikovaný obsah (jeden kód, jedna cesta).

### D6 — Cache: generovat při uložení, ale s otiskem

Ano, vygenerovat při uložení je správně — první zobrazení pak neplatí parsování. Ale **bez otisku by to byl bezpečnostní problém**: po změně politiky by se dál servírovalo HTML podle starých pravidel.

Návrh:

- uložit do post meta `_wp_texy_html` (hotové HTML) a `_wp_texy_html_fingerprint`,
- fingerprint = `sha256` ze: zdrojový text + ID a verze politiky + `Texy::Version` + locale + verze render configu,
- při renderu: pokud fingerprint sedí, vrátit HTML; jinak vyrenderovat a přepsat,
- invalidace: `save_post`, změna autora, změna globální politiky (epoch option), upgrade pluginu/Texy, změna locale.

Tím je cache optimalizace a nikdy nerozhoduje o bezpečnosti (§10 dokumentu).

### D7 — Režim určuje typ příspěvku, rozhoduje příznak u příspěvku

Dvě úrovně, obě potřeba:

- **Nastavení**: které post typy jsou Texy (výchozí chování pro nové příspěvky).
- **Příznak** `_wp_texy` u konkrétního příspěvku: jediné, podle čeho se rozhoduje render i vypnutí editorů.

Příznak se zapisuje při každém uložení (i jako `0`), takže:

- nový příspěvek v Texy typu → `_wp_texy = 1`,
- autor ho může v metaboxu vypnout → `_wp_texy = 0`,
- starší HTML příspěvky zůstanou bez migrace (`0` nebo chybí).

U nového příspěvku se vypnutí editorů řídí typem (příznak ještě neexistuje), u existujícího příznakem. Tím je model uzavřený: budoucí rozšíření UI (per-post přepínač, nový typ) nevyžaduje migraci dat.

Editory: Gutenberg (`use_block_editor_for_post_type`) i TinyMCE (`user_can_richedit`) vypnuté, zůstane holá `<textarea>`.

### D8 — REST náhled až s WP Texylou

WP Texy! poskytne `wp_texy_render()` a politiku; endpoint, nonce a limitace patří editoru. Tím zůstane WP Texy! funkční bez Texyly a politika zůstane na serveru.

### D9 — Excerpty, feedy, komentáře

| Místo | Hook | Co dělat |
| --- | --- | --- |
| výpis příspěvků | `get_the_excerpt` | `Texy::toText($source)` → `wp_trim_words()`; ne HTML, ne surový Texy |
| RSS/Atom | `the_content_feed` | plné HTML stejnou pipeline jako `the_content` |
| RSS excerpt | `the_excerpt_rss` | jako excerpt |
| komentáře | `comment_text` | profil `guest`, kses kontext `pre_comment_content` |

Důvod: bez toho teče do feedů a výpisů surový Texy text (viditelná syntax), nebo se obsah renderuje dvakrát.

### D10 — Lokalizace patří do otisku

`locale`, `typography` a `hyphenation` mění výstup (české vs. anglické uvozovky, dělení slov). Kdyby locale nebylo v klíči, česká stránka může dostat anglické uvozovky z cache. Proto je locale součástí fingerprintu (D6).

### D11 — Limity

Dokud není editor, není co limitovat: obsah jde přes WP a ten má vlastní limity. Maximální délka vstupu zůstane jen jako pojistka v `wp_texy_render()` (např. 1 MB), aby se nedal renderovat patologický vstup z jiného pluginu.

### D12 — Nastavení Texy! v administraci

- **Výchozí hodnoty jsou v kódu** (`src/Config/defaults.php`), databáze drží jen odchylky od nich. Díky tomu se nová verze pluginu projeví bez migrace a nejde „rozbít" nastavení uložené v DB.
- Administrační stránka (capability `manage_options`, na multisite jen super admin): úprava odchylek, tlačítko **„Obnovit výchozí"** (smaže odchylky) a **export/import JSON** pro přenos mezi weby.
- Každá změna nastavení = nová verze politiky + bump cache epochu (D13).
- Co se nastavuje: mapa syntaxí per profil, HTML politika (whitelist tagů), URL schémata, locale/typografie, které post typy jsou Texy.

### D13 — Vynucení regenerace cache

Cache se regeneruje při každé změně (D6), ale musí jít vynutit i ručně:

- `wp_texy_cache_epoch` (option) — bump při uložení nastavení, změně politiky, upgradu pluginu nebo Texy.
- **WP-CLI**: `wp texy cache flush` a `wp texy cache rebuild [--all]`.
- **Administrace**: tlačítko „Přebudovat cache" vedle nastavení.
- Líná obnova: otisk při renderu (D6) — chybějící nebo neplatná cache se dopočítá sama.

Cache se jen invaliduje, nikdy nemaže obsah příspěvků.

### D14 — WP funkce jako vlastní Texy syntaxe, ne shortcody

Shortcody a oEmbed v MVP **nepodporujeme**: jsou to WordPress makra s vlastní prioritou a chováním, která Texy zdroj rozbíjí (a v Texy kontextu nemají hlavu ani patu).

Místo toho:

- registr `wp_texy_syntaxes` — plugin zaregistruje vlastní Texy syntaxi (např. `wp-gallery`, `wp-video`),
- syntaxe se vykreslí na serveru v rámci Texy pipeline, takže projde stejnou politikou,
- do Texyly se předá v config payloadu (tlačítko, dialog, překlady), takže se v editoru objeví jako rozšíření WP.

Výhody: jedna cesta validace, žádné escapování shortcodů, funkčnost i bez editoru.
---

## 5. Otevřené otázky

- **O1 — `<!--more-->`.** Texy ho umí zachovat jako HTML komentář (`Syntax::HtmlComment`), nebo zobrazí jako text. Otestovat obojí a rozhodnout. Shortcody a oEmbed jsou mimo MVP (D14).
- **O2 — vyřešeno (D7).** Typ příspěvku určuje výchozí režim, příznak `_wp_texy` rozhoduje o konkrétním příspěvku.
- **O3 — Multisite.** Na multisite má `unfiltered_html` jen super admin; profily se tím posunou. Ověřit.
- **O4 — Uninstall.** Aktuální `uninstall.php` maže `texy_settings`, což plugin nikde neukládá. Sepsat seznam options/meta, které plugin vlastní.
- **O5 — Seznam příspěvků.** Sloupec a quick edit s příznakem Texy.
- **O6 — Starší HTML obsah.** Zůstává bez migrace; Texy režim je opt-in per post type. Smíšený web musí fungovat.

---

## 6. Nálezy v existujícím kódu

| # | Soubor | Problém |
| --- | --- | --- |
| F1 | `src/WpToTexyConfigTranslator.php:117` | `allowedTags` se nastaví, ale `allowedClasses`/`allowedStyles` zůstanou `true` → povolený atribut `class` pustí libovolnou třídu. |
| F2 | `src/WpToTexyConfigTranslator.php:106-114` | Neznámý klíč v `allowedSyntax` se tiše ignoruje (`array_key_exists`). Překlep v profilu = „nic se nestalo". Má házet výjimku. |
| F3 | `src/WpToTexyConfigTranslator.php:39` | `wp_kses_allowed_html('post')` natvrdo; kontext musí být parametr. |
| F4 | `uninstall.php:9` | Maže `texy_settings`, který se nikde neukládá; sjednotit na `wp_texy_*`. |
| F5 | repo | Chybí `phpstan.neon`, testy, `README.md`/`readme.txt`. |
| F6 | `composer.json:33` | `"version"` je u pluginu/knihovny nedoporučované. |

---

## 7. Upravený plán vývoje

| Milník | Obsah | Hotovo, když… |
| --- | --- | --- |
| **M1** | Politika a profily: `wp_texy_policy()`, `grants`, oprava translatoru (F1–F3), testy | dané caps → očekávaná politika; žádná politika nepovolí víc než WP; testy z reálného `wp_kses_allowed_html()` |
| **M2** | Render: `wp_texy_render()`, `_wp_texy` režim, `the_content` (9), kses bypass (D4), editory off (D7) | Texy příspěvek se vykreslí; netexy beze změny; chyba = escapovaný text; ukázka s `<script>` v code bloku přežije uložení |
| **M3** | Uložení politiky k obsahu, cache s otiskem (D6), nastavení v administraci s výchozími hodnotami v kódu a resetem (D12), vynucení regenerace cache (D13) | ruční změna politiky zneplatní výstup; autor změněn → přepočet; bez otisku se HTML neservíruje; `wp texy cache rebuild` funguje |
| **M4** | Excerpty, feedy, komentáře (D9) | výpis a feed neobsahují Texy syntaxi; komentář projde guest profilem |
| **M5** | Payload konfigurace pro editor (allowedSyntax, locale, vlastní syntaxe) — bez HTTP | editor umí dostat, co smí autor použít (i když ho zatím kreslí jen textarea) |
| **M6** | Testy integrační (wp-env), dokumentace API, uninstall (O4) | CI zelené, `readme.txt`, API dokumentované |

Pořadí: politiky dřív než render, render dřív než cache, cache dřív než feedy (feedy cache používají). REST náhled a WP Texyla jsou samostatný projekt.

---

## 8. Testovací matice (minimum)

- caps × kontext → politika (unit, bez WP)
- `wp_kses_allowed_html()` reálné výstupy → `allowedTags` (fixtures)
- raw HTML ve zdroji: povolený/zakázaný tag pro každý profil
- code blok s HTML přežije uložení (kses off)
- `wpautop`/`wptexturize` se na Texy obsah neaplikují, na ostatní ano
- excerpt/feed/komentář obsahují HTML, ne Texy syntaxi
- změna locale → jiný otisk → jiný výstup
- změna politiky → stará cache se nepoužije
- nevalidní UTF-8 → escapovaný text, žádné surové HTML
- smíšený web: Texy příspěvek + klasický HTML příspěvek na jedné stránce

---

## 9. Co z ARCHITECTURE.md platí beze změny

§1 (oddělení engine / WP integrace / editor), §2 (rozdělení projektů a jednosměrná závislost), §3 (principy), §4.2–4.4 (dvě vrstvy + URL politika + safe mode jako preset), §5 (autor vs. návštěvník, uložení profilu), §6.1–6.3 (zdroj v DB, pipeline, chyby), §6.5 (wpautop), §10 (cache), §12–13 (admin, uninstall), §14 (testy).

---

## 10. Stav implementace

### M1 — hotovo, k posouzení

- `src/Policy.php` — neměnná politika, `applyTo()`, `fingerprint()`, `syntaxEnabled()`.
- `src/Profiles.php` — profily `guest` / `author` / `trusted`, mapa syntaxí, odvození z capability.
- `src/functions.php` — veřejná `wp_texy_policy()` (bez autora = host).
- `src/WpToTexyConfigTranslator.php` — kontext a autor jako parametry (F3), `allowedClasses`/`allowedStyles` (F1), neznámá syntaxe vyhodí výjimku (F2), `allowedTagsFor()`, chybějící pravidla se zavírají.
- `composer.json` — autoload `files` pro funkce, odebráno `version` (F6).

Ověřeno kouřovým testem (bez WordPressu, se stuby `user_can`/`wp_kses_allowed_html`):

- host: bez HTML, bez tabulek, kód escapovaný, žádný `javascript:` odkaz,
- autor: `<b>` projde podle KSES, `<script>` ne, tabulka ano, `javascript:` odkaz odmítnut,
- trusted: `<script>` projde, ale `javascript:` URL odmítne i tak,
- translator: neznámá syntaxe = výjimka, chybějící classes/styles = `false`.

### Testy a statická analýza

- `phpunit.xml` + `tests/bootstrap.php` (náhrady WP API) + 4 testovací třídy:
  `PolicyTest`, `ProfilesTest`, `TranslatorTest`, `RenderTest`.
- **32 testů, 79 tvrzení, vše zelené** (`vendor/phpunit/phpunit/phpunit`).
- `phpstan.neon` (level 8 + strict rules + deprecation rules), náhrady WP API
  v `phpstan-stubs/wordpress.php`, konstanty v `phpstan-bootstrap.php`.
- **PHPStan bez chyb.** Kód prochází i úrovněmi 9 a 10 (ověřeno `--level=9/10`);
  konfigurace zůstává na 8, protože WordPress API vrací `mixed` a u integračního
  kódu by vyšší úroveň vyžadovala validaci na každé hranici.

Spuštění (PHP 8.4):

```bash
php vendor/phpunit/phpunit/phpunit
php vendor/phpstan/phpstan/phpstan.phar analyse
```

### M1 — zbývá

- Ověření proti skutečnému WordPressu (ne stubům) — až s M2.
- Ověření translatoru na fixtures z reálného `wp_kses_allowed_html()`.

### M2 — hotovo

- `src/Renderer.php` — `render()`, `renderText()`, `excerpt()`: aplikuje politiku,
  mapuje WP locale (`cs_CZ` → `cs`), hlídá max. délku (1 MiB) a NUL bajt.
- `wp_texy_render()` ve `src/functions.php` — veřejná renderovací funkce; při chybě
  vrací escapovaný zdroj (`Renderer::fallback`), nikdy surové HTML; loguje jen při `WP_DEBUG`.
- `src/PostMeta.php` — příznak `_wp_texy` (jediný zdroj pravdy pro render i editory).
- `src/Plugin.php` — WordPress integrace:
  - výchozí Texy typ jen `post`, rozšiřitelný filtrem `wp_texy_post_types`;
  - `the_content` priorita 9: detail = plné HTML, archiv/výpis = textový excerpt
    bez Texy syntaxe (`Renderer::excerpt`);
  - `the_excerpt` pro Texy výpis;
  - vypnutí `wpautop`/`wptexturize` na `wp` pro detail (obnova na `shutdown`);
  - KSES se obchází jen pro požadavek s platným nonce, který ukládá Texy zdroj
    (`init` priorita 99, po `kses_init`);
  - Gutenberg (`use_block_editor_for_post_type`) i TinyMCE (`user_can_richedit`)
    vypnuté pro Texy typy;
  - metabox s nonce, `edit_post`, ignorováním autosave a revizí.
- Testy: **45 testů / 101 tvrzení**, PHPStan level 8 bez chyb.

### M2 — ověřeno na reálném WordPressu

Provedeno na lokálním WordPressu 7.1.5 / PHP 8.4 (dočasné příspěvky a uživatel,
po testu uklizeno):

- uložení přes `save_post` zapíše příznak `_wp_texy` (DB vrací `'1'`, `PostMeta::isTexy()` castuje),
- detail: `<h2>` (ne `h1`), tabulka, `<strong>`, blok kódu s escapovaným `<script>`,
  `javascript:` odkaz odmítnut,
- archiv: `<p class="wp-texy-excerpt">` s plain textem, žádná Texy syntaxe ani tabulka,
- REST `content.rendered`: plné HTML, žádná surová Texy syntaxe,
- KSES: autor bez `unfiltered_html` má bez obchvatu oříznutý `<script>`, s Texy požadavkem
  se filtr odpojí a zdroj zůstane celý,
- Gutenberg vypnutý pro `post`, zapnutý pro `page`,
- výchozí Texy typy jsou jen `['post']`.

**Nalezeno a opraveno při ověřování:**

- obsah začínal `<h1>`; renderer teď nastavuje `headingTop = 2` (titulek stránky je H1),
- Texy 4 používá bloky `/--code php … \--` (**dvě** pomlčky); třípomlčková varianta
  z Texy 3 se vykreslí jako pre s markery. Do dokumentace Texyly patří příklad ve
  syntaxi Texy 4.

**Poznámky:**

- `wp_insert_post()` očekává slashed data (`wp_slash()`); v adminu to řeší `$_POST`.
- REST prošel bez zásahu `wpautop` (výstup je blokové HTML), ale texturize na text
  mimo `<pre>`/`<code>` je potřeba hlídat při dalších vzorcích.
- Archivní excerpt obsahuje i text z bloku kódu; případné filtrování je věc M4.
- Feedy (`the_content_feed`) a komentáře jsou M4.

### M3 — hotovo

- `src/PolicyStore.php` — u příspěvku je uložený **celý snapshot politiky**
  (`_wp_texy_policy`, JSON). Změna definice v kódu tak nemění vykreslení
  staršího obsahu; migrace je vědomé rozhodnutí, ne důsledek upgradu.
- `src/Cache.php` — `_wp_texy_html` + `_wp_texy_html_fingerprint`; otisk obsahuje
  zdroj, politiku, locale, konfiguraci renderu, verzi Texy, verzi pluginu a epochu.
  Při neshodě se HTML nikdy nepoužije. `flushAll()` maže cache všem Texy příspěvkům.
- `src/Settings.php` — výchozí hodnoty v kódu, DB drží jen odchylky; sanitizace,
  export/import JSON, reset. Ukládá se `post_types`, `heading_top`, `typography`,
  `hyphenation`, `excerpt_words`.
- `src/RenderConfig.php` — konfigurace renderu (nadpisy, typografie, dělení slov).
- `src/Admin/SettingsPage.php` — stránka v `options-general.php`, capability
  `manage_options`, nonce, obnovení výchozích hodnot, přebudování cache,
  import/export JSON.
- `src/Cli.php` — `wp texy cache flush` a `wp texy cache rebuild`.
- `Plugin` — po uložení uloží politiku podle autora a **zahřeje cache**; při
  změně autora se politika přehodnotí; upgrade pluginu zvedne epochu.
- REST: u požadavku na jediný Texy příspěvek se odpojí `wpautop`/`wptexturize`
  (`rest_pre_dispatch`), protože akce `wp` v REST neproběhne.

**Ověřeno na reálném WordPressu (E2E, vše OK):**

- po uložení je uložená politika i vyhraněné HTML,
- detail odpovídá cache (otisk sedí),
- ruční podstrčení guest politiky do metadat skutečně zakáže tabulku
  (rozhoduje snapshot, ne aktuální kód),
- `ensurePolicy` vrátí správný snapshot,
- změna `heading_top` v nastavení se projeví až po zneplatnění cache,
- změna autora přehodnotí politiku na `author` s whitelistem tagů,
- `flushAll()` a `rebuildCache()` fungují.

Testy: **71 testů / 149 tvrzení**, PHPStan level 8 bez chyb.

### M3 — poznámky

- Administrační stránka je pokrytá jen staticky (PHPStan) — klikací test v prohlížeči zbývá.
- REST seznamy (`/wp/v2/posts`) nechávají `wpautop` zapnutý i pro Texy příspěvky;
  u seznamů jde o kosmetiku (whitespace), u detailu je vyřešeno.
- Politika se přehodnocuje při každém uložení; pokud autor ztratí práva, obsah
  se při dalším uložení zpřísní. Bez uložení zůstává snapshot beze změny.

### Opravy po review (2026-12-11)

- `filterContent()` a `filterExcerpt()` respektují `post_password_required()`
  a pracují s `$content` (rozdělení na `<!--more-->`/`<!--nextpage-->`), takže
  neuniká obsah chráněný heslem.
- `Cache::put()` ukládá HTML přes `wp_slash()`; `update_post_meta()` hodnotu
  unslashuje, takže bez toho mizely backslashe v ukázkách kódu.
- `requestMarksTexy()` ověřuje `post_ID`, typ příspěvku a `edit_post`; nonce je
  vázaný na konkrétní příspěvek (`wp_texy_save_{ID}`), takže KSES nelze vypnout
  u jiného typu obsahu.
- `ensurePolicy()` doplňuje cache i při nezměněné politice; `wp texy cache rebuild`
  a tlačítko v administraci cache skutečně přebudují.
- `disableTypographyFilters()` dopočítá typografii pro ostatní obsah na stránce;
  archivní/excerpt cesty jdou přes `renderExcerptSafely()` a `Renderer::escape()`
  používá `ENT_SUBSTITUTE`.
- Cache má `FORMAT = 2`, takže se staré otisky po opravě ukládání nepoužijí.

Testy: **93 testů / 185 tvrzení**, PHPStan level 8 bez chyb. Úrovně 9 a 10
neprocházejí (WordPress API vrací `mixed`), konfigurace proto zůstává na 8.


