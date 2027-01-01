# WP Texy! – Architektura

- **Stav dokumentu:** platná architektonická specifikace
- **Verze pluginu:** 0.2.3
- **Veřejné API:** 1
- **Minimální PHP:** 8.4
- **Minimální WordPress:** 7.0
- **Testováno do WordPressu:** 7.2
- **Podporovaná řada WordPressu:** 7.x (beta a RC řady 7 jsou podporované)
- **Engine:** Texy! 4.x
- **Poslední aktualizace:** 2026-12-18

Tento soubor je jediný zdroj pravdy o architektuře WP Texy!. Nahrazuje dřívější `ARCHITECTURE-AUDIT.md`; historie změn je v `CHANGELOG.md`.

---

## 1. Účel projektu

WP Texy! je WordPress integrace textového konvertoru Texy!.

Poskytuje WordPressu bezpečné a jednotné prostředí pro zpracování textu v syntaxi Texy!: engine, bezpečnostní profily, pravidla pro HTML a URL a veřejné API pro další pluginy.

WP Texy! není editor a o žádném konkrétním editoru neví. Editorovou funkcionalitu zajišťují samostatné projekty, které volají veřejné API WP Texy!.

Základní principy:

- zpracování textu a bezpečnostní politika jsou oddělené od WordPress integrace;
- WordPress integrace je oddělená od uživatelského editoru;
- WP Texy! musí být funkční bez jakéhokoliv editoru;
- WP Texy! nesmí mít závislost ani znalost konkrétního editoru.

## 2. Rozdělení projektů

### 2.1 Texy!

Samostatný konverzní engine. Zodpovídá za převod Texy syntaxe do HTML, syntaktická pravidla, HTML a URL politiku, konfiguraci a samotné zpracování textu. Nezná WordPress ani žádný editor.

### 2.2 WP Texy!

WordPress plugin a integrační vrstva. Zodpovídá za:

- načtení a konfiguraci Texy;
- převod WordPress oprávnění na bezpečnostní profily;
- ukládání a zpracování Texy obsahu;
- integraci s WordPress filtry;
- správu příznaku Texy u obsahu;
- veřejné API;
- správu cache a její invalidaci;
- administraci, nastavení a WP-CLI.

### 2.3 Externí editory

WP Texy! nezná Texylu, WP Texylu ani žádný jiný editor. Poskytuje pouze veřejné API; editor (např. Texyla) je samostatný projekt, který API volá. Toolbar, UI, REST náhled, autentizace a nonce patří jemu.

Směr závislosti je vždy **konzument → WP Texy!**, nikdy naopak.

## 3. Základní principy

1. Jednoduchost před zbytečnou abstrakcí.
2. Jednoznačné odpovědnosti komponent.
3. Žádné skryté bezpečnostní rozhodování na straně klienta.
4. Oprávnění autora obsahu jsou oddělena od oprávnění návštěvníka.
5. Starší HTML obsah musí zůstat funkční bez migrace databáze.
6. Texy obsah se ukládá jako zdrojový text, nikoliv jako předem vygenerované HTML.
7. Bezpečnostní politika je stejná pro náhled i publikovaný obsah.
8. Neznámá nebo neplatná konfigurace nesmí vést k povolení dalších možností.
9. Chyba při zpracování nesmí způsobit zobrazení nebezpečného surového HTML.
10. Veřejné API je verzované a zpětně kompatibilní v rámci své verze.
11. WP Texy! nesmí znát žádný konkrétní editor; komunikace jde přes veřejné API.

## 4. Bezpečnostní model

Bezpečnost je rozdělena do nezávislých vrstev.

### 4.1 Povolená syntaxe Texy

`allowedSyntax` určuje, které syntaktické konstrukce smí autor používat. Výchozí princip je fail closed: vše je zakázáno, základní sada je dostupná všem a další syntaxe se přidává podle WordPress oprávnění.

Mapa syntaxí je konstanta `Profiles::SYNTAX` v `src/Profiles.php`. Profily:

- `guest` – základní formátování, odkazy, všechny typy seznamů (`List`, `ListDecimal`, `ListRoman`, `ListAlpha`, `DefinitionList`), citace a bloky kódu (`FencedCode`, `Delimited` + `DelimitedCode`, `DelimitedPre`; kód se escapuje, nevykonává); žádné tabulky, obrázky, nadpisy ani surové HTML;
- `author` – další formátování, odkazy, obrázky, tabulky, nadpisy, bloky kódu a surové HTML (to až podle KSES);
- `trusted` – všechny **vestavěné** syntaxe kromě direktiv (`script`), plné HTML; vlastní syntaxe jen výslovně přes `wp_texy_grants`.

Filtr `wp_texy_grants` je implementovaný a umožňuje upravit mapu syntaxí pro jednotlivé profily. Pozor na past: samotný `block/code` bez `blocks` (`Delimited`) nefunguje, protože delimited bloky řídí nadřazená syntaxe; recept včetně ukázky je v `readme.txt` (FAQ „Can visitors post code in comments?“). Obarvení kódu plugin nedělá — výstup nese třídu `language-*` a zvýraznění řeší téma nebo editor.

### 4.2 HTML politika

`HtmlPolicy` určuje, jaké HTML značky a atributy smí autor vložit přímo do Texy zdroje. Je nezávislá na povolené syntaxi: povolení značky `strong` v HTML politice samo o sobě neznamená povolení syntaxe pro tučné písmo a naopak.

Pro překlad WordPress pravidel se používá `wp_kses_allowed_html()` a `WpToTexyConfigTranslator`:

- uživatel s `unfiltered_html` dostane `allowedTags = true`;
- ostatní dostanou whitelist z KSES pro daný kontext;
- hodnota `true` u značky znamená ve WordPress KSES „bez atributů“, v Texy `allowedTags` naopak „všechny atributy“; překlad proto `true` převádí na prázdný seznam a globální `'*' => true` zahazuje;
- netrusted autorovi se z přeložených atributů odstraňují `class`, `id`, `style` a atributy `on*`, protože `allowedClasses`/`allowedStyles = false` v Texy hlídají jen modifikátory syntaxe, ne surové HTML;
- `allowedClasses` a `allowedStyles` jsou pro netrusted profily vždy `false`;
- chybějící pravidla se zavírají, nikdy neotvírají;
- neznámá syntaxe nebo neplatný atribut je chyba, ne tiché ignorování.

Po `HtmlSanitizePass` ještě surové HTML značky procházejí `HtmlAttributePolicyPass`, který `allowedClasses`/`allowedStyles` dovynutí i na atributech mimo Texy modifikátory — politika tak platí bez ohledu na to, odkud vznikla (translator, filtr `wp_texy_policy`, vlastní syntaxe se širokým `allowedTags`). `style` s allowlistem stylů se maže celý, protože allowlist nejde aplikovat na hodnotu surového atributu. `on*` atributy a `srcdoc` pass odstraňuje každé netrusted politice, takže je široké `allowedTags` z filtru znovu neotevře; trusted (`unfiltered_html`) je má záměrně jako zbytek svého surového HTML. Trusted se pozná podle id profilu a vypnutého nofollow, ne podle `allowedTags`. `ping` pass odstraňuje vždy, i trusted — prohlížeč by kliknutí hlásil na cizí adresu, v obsahu příspěvku nemá co dělat. `srcset` pass kontroluje po jednotlivých kandidátech (parsování podle WHATWG, data URI si drží čárku), protože Texy předá URL politice celou hodnotu a ta vidí jen schéma na začátku; jeden zakázaný kandidát maže celý atribut. Seznam URL atributů v passu je statický záměrně, ne dynamický z `wp_kses_uri_attributes()`, aby bylo pod kontrolou, co se kontroluje.

### 4.3 URL politika

`UrlPolicy` kontroluje povolená schémata URL. Platí pro odkazy a obrázky vytvořené Texy syntaxí i pro URL v surovém HTML.

- odkazy: `http`, `https`, `mailto`; trusted navíc `ftp`;
- obrázky: `http`, `https`;
- relativní URL bez schématu jsou povolené;
- `javascript:` a další nebezpečná schémata jsou odmítnuta vždy, i pro trusted profil;
- URL atributy, které Texy URL politika nezná (`poster`, `longdesc`, `data`, `formaction`, `usemap` a další), kontroluje `HtmlAttributePolicyPass` u všech surových HTML značek podle odpovídajícího pravidla pro odkaz nebo obrázek, takže ani trusted autorovi `poster="javascript:…"` neprojde;
- průnik politik protíná i schémata (jako množiny schémat), takže author ukládající trusted příspěvek nedostane `ftp`, které sám nemá; vzor schémat, který nejde rozparsovat na seznam schémat (`~schéma:|schéma?:~A`), v průniku fail closed nepustí žádné schéma a filtr `wp_texy_policy` jím politiku zúžit nemůže, zatímco skutečné zúžení seznamu schémat filtrem projde.

### 4.4 Safe Mode

Safe Mode není samostatná vlastnost knihovny Texy 4. Ve WP Texy! je to přednastavená politika složená z omezené sady syntaxe, zakázaného nebo omezeného surového HTML, omezených tříd a stylů, restriktivní URL politiky a limitů vstupu. Safe Mode musí být použitelný bez editoru.

## 5. Identita autora a politika

Bezpečnostní politika se nikdy neodvozuje od návštěvníka, který obsah zobrazuje. Rozhodující je autor obsahu.

Příklad: autor s `edit_posts` vytvoří Texy příspěvek, administrátor si ho zobrazí. Výsledek odpovídá oprávněním autora, nikoliv administrátora.

### 5.1 Profily

| Profil | Kdo | HTML | URL |
| --- | --- | --- | --- |
| `guest` | nepřihlášený, komentáře, popisy termínů | žádné | http/https/mailto |
| `author` | `edit_posts` bez `unfiltered_html` | whitelist z KSES | http/https/mailto |
| `trusted` | `unfiltered_html` | vše | http/https/mailto/ftp |

Profil se odvozuje z capability autora (`Profiles::forUser()`), nikdy z aktuálního uživatele.

### 5.2 Snapshot politiky

U příspěvku je uložen **celý snapshot politiky** v metadatu `_wp_texy_policy` (JSON) včetně verze. Samostatné `_wp_texy_policy_version` není potřeba.

Snapshot se vytvoří při uložení příspěvku. Změnil-li se obsah, je snapshot průnikem politiky autora a politiky uživatele, který obsah ukládá; editor bez `unfiltered_html` tak nemůže do trusted příspěvku uložit obsah, který by se vykreslil podle práv autora. K snapshotu se ukládá otisk Texy zdroje a excerptu (`_wp_texy_policy_hash`); zdroj se bere přes `FilteredSourceStore::sourceForPost()` (`post_content_filtered`, u legacy příspěvku zdroj z `post_content`), nikdy z fallback HTML. Podle otisku se pozná skutečná změna obsahu. Bez změny obsahu (rebuild cache, úprava metadat, bulk edit) se užší snapshot zachovává a nikdy se sám nerozšíří na aktuální politiku autora; povýšení autora proto neoživí dříve escapovaný obsah, dokud autor sám obsah nezmění a neuloží. Programatické uložení bez aktuálního uživatele politiku nerozšíří. Autosave a revize snapshot nemění.

Render používá průnik snapshotu, aktuální politiky autora a aktuální definice profilu, ke kterému snapshot patří; URL politika a nofollow se vždy přebírají z aktuální politiky. Upgrade pluginu ani změna definice profilů tak nemůže použít širší práva, než autor má nyní.

Změna oprávnění autora se projeví při dalším renderu i bez dalšího uložení příspěvku: snapshot se ořízne na aktuální práva.

## 6. Ukládání a vykreslování obsahu

### 6.1 Zdrojový text

Texy zdroj se ukládá v `post_content_filtered`, které WordPress nikdy nevypisuje. V `post_content` je bezpečné fallback HTML: zdroj vykreslený podle politiky příspěvku a prohnaný přes `wp_kses_post()`, se značkami `<!--more-->`/`<!--nextpage-->` vloženými zpět mezi segmenty, aby teaser a stránkování fungovaly i bez pluginu. Deaktivace ani smazání pluginu proto není bezpečnostní riziko — WordPress vypíše fallback HTML, ne zdroj. Vyhledávání, RSS a cizí pluginy vidí hotové HTML místo Texy syntaxe.

Příspěvek je označen metadatem `_wp_texy = 1`. Příspěvky bez tohoto příznaku zůstávají zpracovány standardně WordPressem.

Příznak je jediný zdroj pravdy pro render i pro vypnutí editorů. Ukládá se při každém uložení (i jako `0`), takže „chybí“ znamená starší obsah bez rozhodnutí, ne „není Texy“ s nejasným původem.

Starší (legacy) příspěvek má příznak, prázdné `post_content_filtered` a zdroj stále v `post_content`. Dál se renderuje a převede se při příštím uložení, nebo hromadně přes `wp texy migrate-filtered` (bez `--apply` jen vypíše, co by převedl; převod je idempotentní, takže přerušený běh se opakováním dokončí). Selhaný zápis příspěvek nepřeruší dávku: migrace ho nahlásí (`failed`, CLI varování), nechá legacy a příští běh ho zkusí znovu. Příspěvek s prázdným zdrojem legacy není. Staré revize v původním formátu se nepřevádějí hromadně; jejich obnovení rodiče převede stejně jako běžné uložení. Migrace běží jen pro aktuální web — na multisite se spouští pro každý web zvlášť (`wp --url=… texy migrate-filtered --apply`). Do převodu pro legacy příspěvek platí staré riziko deaktivace a nouzový sanitizér.

Fallback HTML se přegeneruje při každém uložení a při `wp texy cache rebuild` (změna politiky, nastavení nebo práv autora). Mezi tím může být starší než aktuální politika, ale vždy je to HTML po `wp_kses_post()`, takže bezpečné; živý render vždy používá aktuální politiku.

### 6.2 KSES a ukládání

WordPress při ukládání používá `wp_filter_post_kses` na `content_save_pre` i `content_filtered_save_pre`, který by ořezal HTML uvnitř Texy zdroje (ukázky kódu). KSES se proto nikdy nevypíná: běží jako core a `FilteredSourceStore` ve filtru `wp_insert_post_data`, který zná identitu příspěvku, obnoví jen zdroj ve `post_content_filtered` a přegeneruje fallback HTML. Chyba v této výjimce může poškodit zdroj, ne vytvořit XSS, protože core filtered pole nevypisuje.

Pravidla uložení:

- Ověřené uložení z klasického editoru (nonce vázaný na příspěvek, `edit_post`, Texy post typ, zaškrtnuté Texy): formulář posílá zdroj v `post_content`, store ho přesune do `post_content_filtered`. Kontrakt filtrů: na zdroj se uplatní `content_save_pre` právě jednou, bez KSES (store ho při obnovení zdroje dočasně odebere a vrátí, i při výjimce filtru), takže cizí plugin upravující zdroj přes `content_save_pre` se uplatní a ukázky kódu přežijí. Core tytéž filtry už spustil na příchozí `post_content`, ale ten výsledek se zahazuje a přehrání začíná z neosanitizované hodnoty formuláře — filtr s vedlejšími účinky tedy běží dvakrát, jeho transformace se zapíše jednou. `content_filtered_save_pre` se na zdroj neuplatní (core ho spustil na příchozí filtered pole, které store přepíše) a ostatní cesty uložení (REST `texy_source`, programatické) neuplatní na zdroj ani jeden z hooků.
- Autosave ověřeného příspěvku nese zdroj stejně; revize nesou zdroj přes filtr `_wp_post_revision_fields` (jen pro Texy příspěvky — core drží výsledek filtru ve statické proměnné, takže store pole u ne-Texy příspěvků zase odebírá) a obnovení revize zdroj i fallback vrátí společně.
- Jakékoli jiné uložení Texy příspěvku (Quick Edit, cron, import, REST úprava jen `content`, jiný plugin): uložený zdroj má přednost a fallback HTML se z něj přegeneruje. Neověřená úprava `post_content` se tedy přepíše, nikdy se tiše nepřevezme jako zdroj. Editorová integrace musí posílat zdroj formulářem nebo REST polem `texy_source`.
- Ověřené odškrtnutí Texy vyčistí `post_content_filtered` a obsah formuláře zůstane pod core KSES — příspěvek se převede zpět na běžný.
- Nový příspěvek bez ID: přes REST pole `texy_source` (viz níže), programaticky přes `meta_input` s `_wp_texy = 1`, nebo klasickým editorem z auto-draftu.

Excerpt se pod KSES vypínat nesmí: čte se přes `get_the_excerpt()` i pro WordPress embed, REST a témata. Explicitní excerpt Texy příspěvku se proto při čtení sanitizuje standardním post KSES; běžný `the_excerpt` ho potom vykreslí bezpečnou textovou formou.

REST: pole `texy_source` na Texy post typech. Čtení vyžaduje `edit_post` na příspěvku (zdroj může obsahovat skryté poznámky), jinak vrací `null`. Zápis přes `rest_pre_insert_{post_type}` uloží zdroj do filtered pole, označí příspěvek a vygeneruje fallback; `content.raw` zůstává bezpečné HTML. Gutenberg je pro Texy typy vypnutý jako dosud.

Když plugin nemůže nabootovat (nepodporovaná verze WordPressu nebo PHP, chybějící `mbstring`, chybějící `vendor/`), zůstane při aktivním pluginu nouzový sanitizér z `Compat\Requirements`: obsah a excerpt příspěvků s `_wp_texy = 1` projdou `wp_kses_post()` (chrání legacy příspěvky a excerpt), při zapnutých Texy komentářích/popisech termínů se jejich HTML escapuje stejně, jako by je escapoval guest profil.

Cizí volání `the_content` bez `setup_postdata()` už guard nepotřebuje: `post_content` je bezpečné HTML a zdroj se přes něj nepředává. Index hashů zdroje (`SourceHashIndex`) byl odstraněn; option `wp_texy_source_hashes` maže upgrade i uninstall.

### 6.3 Renderovací pipeline

1. WordPress předá obsah do filtru `the_content`; WP Texy! běží na prioritě 5, tedy před `do_blocks` (9) a oEmbedem.
2. WP Texy! zjistí, zda je aktuální příspěvek označen jako Texy. Není-li, obsah projde beze změny.
3. U heslem chráněného příspěvku vrátí `$content` (formulář), nikdy ne zdroj.
4. Ověří původ `$content`: musí přesně odpovídat některému tvaru fallback HTML, který WordPress umí vyrobit z uloženého příspěvku (celý obsah, stránky po `<!--nextpage-->`, teaser/detail/noteaser po `<!--more-->`, archivní odkaz `the_content_more_link`). K odpovídajícímu fallback segmentu se najde zdrojový segment a renderuje se ten. Při neshodě obsah do Texy nevstoupí a projde `wp_kses_post()`; nikdy se nepředá surové HTML.
5. Ověří autora, načte snapshot politiky a použije jej jen v rozsahu aktuálních práv autora.
6. Texy převede zdrojový segment do HTML s HTML a URL politikou. V archivu se plný výpis nedělá, použije se textový excerpt ze zdroje bez shortcodů.
7. Výsledek se vrátí; při jakékoli chybě (render, politika, konfigurace, otisk, cache I/O) se vrátí escapovaný zdroj (`Renderer::fallback()`), v archivu jen zkrácený výpis (`Renderer::excerptFallback()`), nikdy surové HTML a nikdy 500. Skryté `/--comment` bloky se z fallbacku odstraňují, aby autorovy neveřejné poznámky neunikly ani při chybě renderu.

### 6.4 WordPress filtry

Implementované oblasti:

| Oblast | Hook | Profil |
| --- | --- | --- |
| obsah | `the_content` | autor příspěvku |
| výňatek | `the_excerpt` | autor příspěvku |
| RSS výňatek | `the_excerpt_rss` | autor příspěvku |
| komentáře | `comment_text` | guest (opt-in, výchozí vypnuté) |
| popisy termů (všechny taxonomie) | `term_description` | guest (výchozí zapnuté) |
| RSS/Atom obsah | `the_content` ve feedu | autor příspěvku |

`get_the_excerpt` je u Texy příspěvku chráněn sanitizací explicitního excerptu; pokrývá tak WordPress embed, REST a přímé čtení šablonou. Sanitizace je záměrně před `wp_trim_excerpt`, aby měl WordPress při čtení i dalším filtrování už jen bezpečný řetězec.

Po aktivaci běží Texy pro vlastní obsah majitele: výchozí post typy jsou `post` a `page`, popisy termínů (`terms`) jsou zapnuté, typografie a dělení slov také. Komentáře (`comments`) jsou opt-in a ve výchozím stavu vypnuté, protože jde o obsah návštěvníků — zapnout je má vědomě majitel webu. Každá věc jde v nastavení samostatně zapnout i vypnout. Guest zdroj (komentář i popis termínu) delší než 16 KiB se nerenderuje, ale vypíše escapovaný jako text.

Guest zdroj prochází při uložení core KSES řetězcem (`pre_comment_content`, `pre_term_description`), který ho čte jako HTML: atomické elementy (`iframe`, `noembed`, `noframes`, `script`, `style`, `textarea`, `title`, `xmp`) maže i s obsahem, takže komentář zmiňující `<textarea>` by přišel o celý text až po vzdálené `</textarea>`; `<?php` v ukázce kódu bere jako jeden falešný tag až po další `>` a začátek bloku kódu zmizí; zakázané značky v ukázkách (`<div>`) přijdou o značky a samostatné `>`/`&` zakóduje na entity, které by se v kódu ukázaly dvojitě escapované (`-&amp;gt;`). Plugin proto při zapnutých Texy komentářích/popisech termínů před KSES (priorita 9) zakóduje každé tag-like `<` (před písmenem, `/`, `!`, `?`) na `&lt;`; KSES pak vidí jen text a uložená podoba je bezpečný text i bez pluginu. Guest render před Texy dekóduje entity `&lt;`/`&gt;`/`&amp;` zpět na zdroj, takže značky escapuje guest profil a ukázky kódu ukážou `<?php`, `->`, `?>` i `<script>` přesně. Záměrně psaná entita `&lt;` se v uložené podobě od KSES kódování neliší a dekóduje se stejně; doslovnou entitu v kódu drží dvojité zakódování `&amp;lt;`.

`the_content` v REST reprezentaci prochází standardně; seznamy REST nechávají `wpautop` zapnutý (kosmetika), detail Texy příspěvku filtruje `rest_pre_dispatch`.

### 6.5 WordPress automatické formátování

Texy samo zpracovává odstavce a typografii, proto se na Texy obsah nesmí aplikovat `wpautop` a `wptexturize`.

Implementace:

- na požadavku s Texy příspěvkem (nebo na feedu) se filtry odpojí před během `the_content` a na `shutdown` se obnoví;
- ostatní obsah na stejné stránce dostane odebraný `wptexturize` na priority 9 a odebraný `wpautop` na priority 10, vždy v pořadí `wptexturize` → `wpautop`, aby nepřišel o odstavce;
- u `the_excerpt` se core typografie nahradí wrappery přímo na původních místech priority 10, takže zůstane pořadí včetně `shortcode_unautop`; pro Texy příspěvek wrapper nic neudělá a pro netexy příspěvek zavolá původní filtr;
- při zapnutých Texy komentářích a popisech termínů se odpovídající core typografie odstraní, protože plugin renderuje celý jejich obsah;
- pro REST detail Texy příspěvku se filtry odpojí v `rest_pre_dispatch`.

### 6.6 Chyby

- plný render i excerpt jdou přes `renderSafely()` / `renderExcerptSafely()` a celé výstupní cesty (`the_content`, excerpt, RSS, komentáře, termíny) jsou uzavřené fail-closed: výjimka z filtru třetí strany, poškozených dat ani chyby DB nesmí shodit výstup na 500 ani propustit surové HTML;
- při chybě se vrací escapovaný zdroj v `<pre class="wp-texy-fallback">`; excerpt a archiv vrací jen zkrácený escapovaný výpis, nikdy celý zdroj;
- `wp_texy_policy()` při chybě vrací nejpřísnější politiku (guest bez syntaxí a HTML), `wp_texy_config()` bezpečnou generickou konfiguraci; poškozený snapshot politiky se čte jako nejpřísnější politika, ne jako politika autora;
- házející filtr `wp_texy_grants` spadne na vestavěné profily, házející registrátor vlastních syntaxí se přeskočí a bez verze syntaxí se cache nepoužije;
- uložení příspěvku (`ensurePolicy()`) výjimkou nikdy nespadne; když se užší snapshot nepodaří uložit, pokusí se uložit nejpřísnější politiku a zahodit cache, aby starší širší snapshot nezůstal v platnosti;
- nevalidní UTF-8 se v fallbacku nahradí U+FFFD (`ENT_SUBSTITUTE`);
- chyba se loguje jen při `WP_DEBUG`.

## 7. Veřejné API

Veřejné API je určeno pro další pluginy a integrace.

```php
wp_texy_policy( array $context = [] ): WpTexy\Policy
wp_texy_effective_policy( int $post_id, int $saver_id ): WpTexy\Policy
wp_texy_render( string $source, array $context = [] ): string
wp_texy_source( int $post_id ): ?string
wp_texy_config( array $context = [] ): array
```

`wp_texy_effective_policy()` vrací průnik politiky příspěvku (autor + uložený snapshot) a politiky ukládajícího sestavené stejnou cestou jako snapshot při uložení (`_wp_texy_saver_policy()`, filtr dostane `author_id`/`post_id`/`saver_id` a smí jen zužovat). Je to jediný správný způsob, jak pro editor/náhled získat efektivní politiku: průnik dvou volání `wp_texy_policy()` by filtru zužujícímu podle `saver_id` kontext nedal, takže by se zúžení uplatnilo při uložení, ale ne v náhledu. `saver_id` 0 znamená programové uložení bez uživatele (guest profil ukládajícího, stejně jako při uložení); neplatné ID, neexistující příspěvek i chyba filtru fail closed na nejpřísnější politiku. Funkce je aditivní v rámci API verze 1 (existující kontrakt se nemění, `api_version` se nezvyšuje; konzument ji detekuje přes `function_exists()`).

Příklad:

```php
$html = wp_texy_render(
    $source,
    ['author_id' => $authorId]
);
```

`$context` přijímá:

- `author_id` – autor obsahu; použije se jen tehdy, když není zadán `post_id`;
- `post_id` – volitelné ID příspěvku; autor se bere výhradně z příspěvku (nebo z jeho snapshotu), předaný `author_id` se ignoruje;
- `context` – `post` nebo `comment` pro výběr KSES whitelistu;
- `locale` – locale pro typografii;
- `render_config` – volitelná instance `WpTexy\RenderConfig`; bez ní se použije nastavení pluginu.

`wp_texy_source()` vrací Texy zdroj příspěvku (filtered pole, u legacy příspěvku zdroj z `post_content`) pro serverové integrace, které nemají hádat, kde zdroj leží. Neplatné ID, neexistující a ne-Texy příspěvek i chyba vrací `null`, nikdy fallback HTML. Zdroj může obsahovat skryté poznámky (`/--comment`), takže oprávnění před zobrazením je na volajícím (REST pole proto vyžaduje `edit_post`). Zápis zdroje zůstává formuláři a REST poli, které společně přegenerují fallback i snapshot. Funkce je aditivní v rámci API verze 1, detekce přes `function_exists()`.

API při chybě vrací escapovaný zdroj, nikdy surové HTML.

### 7.1 Konfigurace pro editory

WP Texy! nezná konkrétní editor. Pro editory poskytuje generický payload:

```php
wp_texy_config( array $context = [] ): array
```

Payload obsahuje `api_version`, `profile_id`, `policy_version`, `is_texy`, `allowed_syntax`, `locale`, `render_config`, `post_types`, `comments`, `terms`, `excerpt_words` a `guest_source_limit`. Žádný klíč nesmí být specifický pro Texylu; konzument si je namapuje do svého UI.

`comments` a `terms` jsou příznaky zapnutí Texy komentářů a popisů termínů pod stejnými názvy jako v nastavení — editorová integrace z nich pozná, zda majitel komentáře vědomě zapnul (opt-in, výchozí `false`), aniž by sahala do nastavení pluginu. `excerpt_words` je nastavený počet slov výpisu. `guest_source_limit` je bajtový strop guest zdroje (`Plugin::MAX_GUEST_SOURCE_LENGTH`, 16 KiB) přímo z konstanty renderu, aby počítadlo bajtů v editoru nemohlo ujít render capu; nad limitem se guest zdroj nerenderuje, jen escapovaně vypíše. Klíče jsou aditivní v rámci API verze 1 (konzument je detekuje přítomností klíče); při chybě konfigurace vrací fail-closed payload `comments: false`, `terms: false` a tentýž limit.

`is_texy` je `true`/`false` při předaném `post_id`, jinak `null`. `allowed_syntax` je surová mapa politiky; klíč `*` znamená „všechny vestavěné syntaxe kromě explicitně vypnutých“ (trusted profil). Vlastní syntaxe musí být v mapě výslovně (`true`), nestačí wildcard.

Plugin oznamuje dostupnost API akcí `wp_texy_loaded` a konstantou `WP_TEXY_API_VERSION`. Verze API je nezávislá na verzi pluginu.

Filtr `wp_texy_policy` (jen zúžení), `wp_texy_grants` a registr `wp_texy_syntaxes` jsou implementované. Validace zúžení bere wildcard `*` jako pokrytí pouze vestavěných syntaxí; vlastní syntaxe musí být v základní politice výslovně.

`wp_texy_syntaxes` vrací seznam callable `function (Texy $texy): void`, které zaregistrují vlastní inline/block syntaxi. Registrují se **před** aplikací politiky, takže je politika může jen povolit nebo zakázat; bez záznamu v `wp_texy_grants` zůstávají vypnuté. Pro cache musí rozšíření dodat stabilní verzi filtrem `wp_texy_syntaxes_fingerprint`.

## 8. Editory a veřejné API

WP Texy! nezná konkrétní editor. Sám vypíná blokový editor (`use_block_editor_for_post_type`) i TinyMCE (`user_can_richedit`) pro nakonfigurované Texy post typy, takže zůstane holá `<textarea>` a Gutenberg nemůže Texy zdroj přepsat na bloky.

Editor (např. Texyla) je externí konzument: přes veřejné API získá politiku a konfiguraci a vykreslí náhled. Toolbar, dialogová okna, REST endpoint, autentizace a nonce patří jemu. WP Texy! zůstává funkční i bez editoru.

Server vždy rozhoduje, jakou syntaxi a HTML může daný autor použít; klient si politiku nesmí určovat.

## 9. Cache

Cache je optimalizace, nikoliv zdroj bezpečnostních rozhodnutí.

Ukládá se do jednoho post meta `_wp_texy_html` jako záznam s více sloty
otisk => HTML (formát 4; starší `_wp_texy_html_fingerprint` zůstává jen
kvůli úklidu). Celek, stránka po `<!--nextpage-->`, detail s kotvou
`<!--more-->`, REST tvar i excerpt mají každý vlastní otisk a nesmí se
navzájem přepisovat. Drží se nejvýše 6 slotů a záznam do 1 MiB; nejstarší sloty
vypadnou první a větší HTML se nekešuje. Při souběžných zápisech zůstane
celý záznam jedné generace — nejhůř se ztratí slot, nikdy se nepoužije
HTML patřící k jinému otisku.

Chybový fallback se nikdy nekešuje jako úspěšné HTML: přechodná chyba
registrátoru syntaxe ani zdroj nad limit nesmí pro daný otisk zůstat
v cache natrvalo. Rebuild počítá a hlásí jen příspěvky, pro které je
po něm v cache skutečně platné HTML celého obsahu.

Excerpt se kešuje ve stejném záznamu jako plné HTML, jen s vlastní
variantou otisku včetně počtu slov, a renderuje se z nejvýše prvních
8 KiB zdroje (`Renderer::EXCERPT_SOURCE_LENGTH`); u příspěvku, jehož
viditelný text začíná až za limitem, může být výpis kratší nebo prázdný.
Komentáře a popisy termínů se nekešují (nemají příspěvkovou identitu
pro klíč a invalidaci), místo toho se guest zdroj delší než 16 KiB
(`Plugin::MAX_GUEST_SOURCE_LENGTH`) nerenderuje a vypíše se escapovaný
jako text. Ani jeden z těchto výstupů tak nemůže při každém anonymním
requestu stát sekundy CPU.

Otisk obsahuje zdrojový text, politiku, locale, konfiguraci renderu, verzi Texy, verzi pluginu, epochu, formát cache a **fingerprint vlastních syntaxí**. Při neshodě se HTML nikdy nepoužije.

Vlastní syntaxe z `wp_texy_syntaxes` musí dodat stabilní verzi filtrem `wp_texy_syntaxes_fingerprint`; změna verze invaliduje cache. WP Texy! closures nehashuje. Pokud jsou vlastní syntaxe zaregistrované a fingerprint chybí nebo není string, cache se pro daný request nepoužije (nečte se ani nezapisuje). Při `ensurePolicy()` (uložení příspěvku) se stará cache fyzicky zahodí; běžný `filterContent()` ji pouze obejde a vyrenderuje obsah znovu.

Filtry `wp_texy_syntaxes` a `wp_texy_syntaxes_fingerprint` musí být v rámci jednoho requestu deterministické.

Invalidace:

- změna obsahu, autora, politiky nebo nastavení;
- upgrade pluginu nebo Texy;
- změna locale;
- ruční `wp texy cache flush` / `rebuild` nebo tlačítko v administraci.

Limit záznamu cache (1 MiB) platí pro serializovaný JSON záznam, ne jen pro součet délek HTML před kódováním. Cache se ukládá přes `wp_slash()`, protože `update_post_meta()` hodnotu unslashuje; jinak by HTML přišlo o backslashe v ukázkách kódu. Formát cache je verzovaný (`Cache::FORMAT`).

## 10. Administrace a WP-CLI

Administrační stránka je v *Nastavení → WP Texy!*, capability `manage_options`, s nonce. Umožňuje:

- vybrat Texy post typy (výchozí `post` a `page`);
- zapnout komentáře (opt-in) a vypnout/zapnout popisy termínů (výchozí zapnuté);
- nastavit nejvyšší úroveň nadpisu, typografii, dělení slov a délku výňatku;
- obnovit výchozí hodnoty, exportovat/importovat JSON a přebudovat cache.

Na stránku nastavení vede i odkaz „Nastavení“ v seznamu pluginů (`plugin_action_links`), aby majitel opt-in přepínače našel.

WP-CLI:

```bash
wp texy cache flush
wp texy cache rebuild
wp texy migrate-filtered [--apply]
```

## 11. Uninstall

Při deaktivaci pluginu se žádná data nemažou.

Při úplném odinstalování plugin maže jen odvozená data:

- options `wp_texy_settings`, `wp_texy_cache_epoch`, `wp_texy_version`;
- post meta cache `_wp_texy_html`, `_wp_texy_html_fingerprint`.

Příznak `_wp_texy`, snapshot `_wp_texy_policy` a jeho hash se **nemažou**: zdroj v `post_content_filtered` a bezpečné HTML v `post_content` zůstávají, takže web bez pluginu dál vypisuje čitelný obsah a reinstalace najde zdroj i politiku nedotčené. Option `wp_texy_source_hashes` po starém guardu se maže také.

Na multisite `uninstall.php` projde všechny weby sítě vždy: smazání pluginu odstraní soubory pro celou síť a v době odinstalace už je plugin všude deaktivovaný, takže network aktivaci ověřit nelze. Weby, které plugin nikdy nepoužily, nemají co mazat.

Obsah příspěvků se nesmí automaticky mazat ani převádět.

## 12. Distribuce a vydání

Instalační ZIP se sestavuje z produkčních závislostí:

```bash
composer install --no-dev --optimize-autoloader
php tools/build-zip.php
```

Výsledkem je `build/wp-texy.zip` s `texy.php`, `uninstall.php`, `src/`, `languages/`, `vendor/`, `readme.txt`, licencí a changelogem. Testy, dokumentace, PHPStan/PHPUnit konfigurace a vývojové balíčky se do ZIPu nekopírují.

Překladové katalogy se v repozitáři drží jen jako `.po` (a `.pot`); binární `.mo` se netrackuje a build ho z `.po` zkompiluje vlastním deterministickým kompilátorem `tools/compile-mo.php` (bez msgfmt/WP-CLI) přímo do ZIPu. Případné zastaralé `.mo` z pracovního stromu build do archivu nepustí a `check-package.php` ověří, že každé `.po` má v ZIPu své `.mo` a naopak.

Build nejdřív ověří povinné soubory, runtime Texy a nepřítomnost vývojových závislostí, poté sestaví archiv deterministicky (pevné timestampy, seřazené položky) do dočasného adresáře. Předchozí ZIP se atomicky nahradí až po úspěšném ověření; při chybě zůstane zachovaný. `tools/check-package.php` kontroluje strukturu hotového archivu. Build i kontrola balíčku odmítnou `debug.php` a soubory `*.log`; do produkční distribuce nepatří.

Workflow `.github/workflows/release.yml` se spouští na tag `v*`. Publikace závisí (`needs`) na jobu `checks`, který přes reusable workflow spustí celé CI (jednotkové testy a PHPStan na PHP 8.4/8.5/8.6, integrační testy proti pinovanému WordPressu 7.0 a 7.2, balíčkové kontroly) — červené CI vydání zastaví. Teprve potom ověří shodu tagu s hlavičkou, konstantou `WP_TEXY_VERSION` i `Stable tag`, sestaví ZIP, zkontroluje jeho strukturu a determinismus, nainstaluje balíček do čistého WordPressu a přiloží ZIP k GitHub Release.

## 13. Testování a kvalita

Projekt používá PHP 8.4+ a Texy 4.x. Konkrétní počty testů dokumentace neuvádí, aby nezastarávaly; aktuální čísla vypíše PHPUnit.

- PHPStan level 8 + strict a deprecation rules;
- PHPUnit unit (`phpunit.xml`) v CI na PHP 8.4, 8.5 a 8.6;
- PHPUnit integrační proti reálnému WordPressu (`phpunit-integration.xml`, `WP_LOAD_PATH`) v CI pinovaně na WordPress 7.0 (minimum) a 7.2 (tested up to);
- unit testy translatoru, profilů, rendereru, cache, politik, WP filtrů, KSES, komentářů, termínů a feedů;
- integrační CI job připraví WordPress, aktivuje plugin a spustí integrační suite;
- package CI job sestaví ZIP, ověří strukturu, determinismus, čistou instalaci a vykreslení Texy;
- integrační testy REST pole `texy_source` (vytvoření bez ID, oprávnění čtení, úprava jen `content`); REST náhled patří konzumentovi/editoru.

Integrační testy se spouští například:

```bash
WP_LOAD_PATH=/var/www/html/wp-load.php vendor/bin/phpunit -c phpunit-integration.xml
```

Zvláštní pozornost patří rozdílu mezi oprávněním autora, oprávněním návštěvníka, povolenou Texy syntaxí, povoleným surovým HTML a povolenými URL.

## 14. Aktuální stav a plán

### Hotové

- M1: politiky, profily, translator, testy.
- M2: render API, `_wp_texy`, `the_content`, vypnutí editorů, metabox.
- M3: snapshot politiky, cache s otiskem, nastavení, WP-CLI, REST detail.
- M4: výňatky, RSS výňatek, komentáře, popisy termínů, typografie ve feedech.
- M5: `wp_texy_config()`, `post_id` se snapshottem, filtr `wp_texy_policy` (jen zúžení), filtr `wp_texy_grants`, registr `wp_texy_syntaxes`.
- M6: integrační testy proti reálnému WordPressu, GitHub Actions CI (unit i integrační job) a release workflow; vydání 0.2.0 tagem `v0.2.0`.

### Zbývá

- rozhodnutí: výchozí Texy post typy vs. Gutenberg, odebrání typu a `_wp_texy`, snapshot vs. změna práv;
- druhý `wp_kses` pro guest/author jako defense-in-depth.

## 15. Klíčová rozhodnutí a limity

- **Snapshot politiky** je vědomá volba: snapshot práva jen zužuje. Odebrání práv autora se projeví při dalším renderu (průnik snapshotu s aktuální politikou), povýšení autora naopak dříve escapovaný obsah neoživí, dokud autor obsah sám nezmění a neuloží; při změně obsahu snapshot zužuje i ukládající uživatel.
- **Výchozí `post_types = ['post', 'page']`** vypíná Gutenberg příspěvkům a stránkám, i netexy. Je to výchozí chování, ne náhoda; v nastavení jde každý typ zvlášť vypnout.
- **Odebrání post typu z nastavení** nemaže existující `_wp_texy`; takový obsah se dál renderuje jako Texy, ale editor se zapne. Řešení je otevřené.
- **Cache v post meta** je jednoduchá a bezpečná, ale u velkých webů nafukuje DB; objektová cache nebo vlastní tabulka je možné budoucí optimum.
- **Druhý `wp_kses`** pro guest/author dnes chybí; spoléháme na Texy HTML a URL politiku.
- **Komentáře** jsou opt-in (výchozí vypnuté), **termíny** výchozí zapnuté; obojí používá guest profil včetně bloků kódu a všech typů seznamů. Změna guest mapy zvedla `Profiles::VERSION` na 5.
- **REST náhled** patří konzumentovi/editoru; WP Texy! dodává jen render API a konfiguraci.
- **Filtry `wp_texy_policy` a `wp_texy_grants`** jsou implementované; politika se smí jen zúžit a URL vzory musí zůstat stejné.
- **WP Texy! nezná žádný editor**; veškerá integrace jde přes `wp_texy_*` API a žádný hook nesmí být pojmenovaný podle editoru.

## 16. Konvence

- funkce: `wp_texy_*`;
- hooky: `wp_texy_*` (podtržítka, ne slash);
- třídy: `WpTexy\*`;
- konstanty: `WP_TEXY_*`;
- options/meta: `wp_texy_*` / `_wp_texy_*`.
