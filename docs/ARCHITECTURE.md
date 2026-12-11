# WP Texy! – Architektura projektu

- **Stav dokumentu:** pracovní architektonická specifikace
- **Verze pluginu:** 0.0.3
- **Veřejné API:** 1
- **Minimální PHP:** 8.4
- **Engine:** Texy! 4.x

---

## 1. Účel projektu

WP Texy! je WordPress integrace textového konvertoru Texy!.

Jeho úkolem je poskytovat WordPressu bezpečné a jednotné prostředí pro zpracování textu v syntaxi Texy!, včetně řízení oprávnění, bezpečnostních pravidel a veřejného API pro další pluginy.

WP Texy! není editor. Editorovou funkcionalitu zajišťuje samostatná knihovna Texyla a její WordPress integrace.

Základním principem je oddělení:

- zpracování textu a bezpečnostní politiky;
- WordPress integrace;
- uživatelského editoru.

WP Texy! musí být funkční i bez instalované Texyly.

## 2. Rozdělení projektů

### 2.1 Texy!

Samostatný konverzní engine.

Zodpovídá za:

- převod Texy syntaxe do HTML;
- syntaktická pravidla;
- bezpečnostní politiku HTML;
- URL pravidla;
- konfiguraci a profily;
- samotné zpracování textu.

Nezná WordPress ani Texylu.

### 2.2 WP Texy!

WordPress plugin a integrační vrstva.

Zodpovídá za:

- načtení a konfiguraci Texy;
- převod WordPress oprávnění na bezpečnostní profily;
- ukládání a zpracování Texy obsahu;
- integraci s WordPress filtry;
- správu příznaku Texy u obsahu;
- veřejné API;
- REST API pro náhled;
- správu cache a invalidaci;
- administraci a nastavení.

### 2.3 Texyla

Samostatná editorová knihovna.

Zodpovídá za:

- editorové rozhraní;
- textarea;
- toolbar;
- JavaScript a CSS;
- editorovou konfiguraci;
- náhled obsahu;
- komunikaci se serverem přes definovaný kontrakt.

Texyla neřeší WordPress oprávnění. Bezpečnostní rozhodnutí vždy provádí server.

### 2.4 WP Texyla

Samostatný WordPress plugin, který propojuje Texylu s WP Texy!.

Zodpovídá za:

- integraci editoru do WordPress administrace;
- napojení na klasický editor;
- předání konfigurace editoru;
- komunikaci s REST API WP Texy!.

Závislostní směr:

**WP Texyla → Texyla + WP Texy!**

WP Texy! nesmí být závislé na WP Texyle ani na Texyle.

## 3. Základní architektonické principy

1. Jednoduchost před zbytečnou abstrakcí.
2. Jednoznačné odpovědnosti jednotlivých komponent.
3. Žádné skryté bezpečnostní rozhodování na straně klienta.
4. Oprávnění autora obsahu jsou oddělena od oprávnění návštěvníka.
5. Starší HTML obsah musí zůstat funkční bez nutnosti migrace databáze.
6. Texy obsah se uchovává jako zdrojový text, nikoliv jako předem vygenerované HTML.
7. Bezpečnostní politika musí být jednotná pro náhled i publikovaný obsah.
8. Neznámá nebo neplatná konfigurace nesmí vést k povolení dalších možností.
9. Chyba při zpracování nesmí způsobit zobrazení nebezpečného surového HTML.
10. Veřejné API musí být verzované a zpětně kompatibilní v rámci své verze.

## 4. Bezpečnostní model

Bezpečnost je rozdělena do několika nezávislých vrstev.

### 4.1 Povolená syntaxe Texy

`allowedSyntax` určuje, které syntaktické konstrukce smí autor používat.

Například:

- tučné a kurzíva;
- odkazy;
- obrázky;
- tabulky;
- nadpisy;
- bloky kódu;
- surové HTML.

Výchozí princip:

- vše je zakázáno;
- základní sada syntaxe je dostupná všem;
- další syntaxe se přidává podle WordPress oprávnění;
- nepřítomná syntaxe zůstává zakázaná.

Mapa syntaxí je dnes konstanta `Profiles::SYNTAX` v `src/Profiles.php`. Filtr `wp_texy_grants` pro její rozšíření je plánován (viz `ARCHITECTURE-AUDIT.md`, D12); do té doby se mění v kódu.

### 4.2 HTML politika

`HtmlPolicy` určuje, jaké HTML značky a atributy smí autor vložit přímo do Texy zdroje.

Tato politika je nezávislá na povolené syntaxi.

Například povolení značky `strong` v HTML politice samo o sobě neznamená, že je povolena syntaxe pro tučné písmo. A naopak.

Pro překlad WordPress pravidel se používá `wp_kses_allowed_html()` a třída `WpToTexyConfigTranslator`.

Třídy a styly musí mít vlastní pravidla. Nesmí zůstat implicitně povolené jen proto, že jsou povoleny některé HTML značky.

### 4.3 URL politika

`UrlPolicy` kontroluje povolená schémata URL.

Platí pro odkazy a obrázky vytvořené Texy syntaxí i pro URL v surovém HTML.

Povolení HTML atributu `href` samo o sobě neznamená povolení libovolného URL schématu.

### 4.4 Safe Mode

Safe Mode není samostatná vlastnost knihovny Texy 4.

Ve WP Texy! je Safe Mode přednastavená bezpečnostní politika složená z:

- omezené sady `allowedSyntax`;
- zakázaného nebo omezeného surového HTML;
- omezených tříd a stylů;
- restriktivní `UrlPolicy`;
- limitů vstupního textu;
- případných dalších limitů zpracování.

Safe Mode musí být možné použít bez editoru.

## 5. Oprávnění a identita autora

Bezpečnostní politika se nikdy nesmí odvozovat od návštěvníka, který obsah právě zobrazuje.

Rozhodující je autor obsahu.

Příklad:

- autor s oprávněním `edit_posts` vytvoří Texy příspěvek;
- administrátor si příspěvek zobrazí;
- výsledek musí odpovídat oprávněním autora, nikoliv administrátora.

Stejně tak anonymní návštěvník nesmí způsobit změnu bezpečnostní politiky.

### 5.1 Ukládání profilu

Implementováno: u příspěvku je uložen **celý snapshot politiky** v metadatu `_wp_texy_policy` (JSON) včetně verze. Samostatné `_wp_texy_policy_version` proto není potřeba.

Při uložení nebo změně autora se politika vyhodnotí podle oprávnění autora a snapshot se uloží. Render čte snapshot, takže upgrade pluginu ani změna definice profilů nemění vykreslení staršího obsahu; migrace je vědomé rozhodnutí.

Změna oprávnění autora bez dalšího uložení obsah nezmění. Je to vědomé pravidlo (žádné tiché zvýšení práv); revalidace na pozadí zůstává otevřený úkol.

## 6. Ukládání a vykreslování obsahu

### 6.1 Zdrojový text

Texy obsah se ukládá jako původní Texy text.

HTML se generuje až při vykreslování.

WordPress příspěvek je označen metadatovým příznakem:

`_wp_texy = 1`

Příspěvky bez tohoto příznaku zůstávají zpracovávány standardním způsobem WordPressu.

Není požadována hromadná migrace starších příspěvků.

### 6.2 KSES a ukládání

WordPress může při ukládání obsahu použít `wp_filter_post_kses`, který může odstranit části Texy syntaxe.

Pro označený Texy obsah je proto potřeba vyřešit bezpečné uchování zdrojového textu.

Případné omezení KSES musí platit pouze pro Texy obsah a nesmí globálně oslabit ochranu WordPressu.

Ochrana se přesouvá do řízeného zpracování na serveru, nikoliv pryč.

Výsledné HTML musí stále podléhat odpovídající bezpečnostní kontrole.

### 6.3 Renderovací pipeline

Cílový tok:

1. WordPress předá obsah ke zpracování.
2. WP Texy! ověří, zda je obsah označen jako Texy.
3. Ověří identitu autora a příslušnou bezpečnostní politiku.
4. Načte odpovídající konfiguraci.
5. Texy převede zdrojový text do HTML.
6. Výsledné HTML projde požadovanou bezpečnostní kontrolou.
7. WordPress zobrazí výsledek.

Při chybě se nesmí zobrazit surový vstup jako HTML.

### 6.4 WordPress filtry

První implementovanou oblastí je `the_content`.

Další oblasti k posouzení:

- `the_excerpt`;
- komentáře;
- popisy kategorií a štítků;
- RSS a další feedy;
- REST reprezentace obsahu.

Každý typ obsahu musí mít správně určenou identitu autora a odpovídající kontext HTML pravidel.

### 6.5 WordPress automatické formátování

Texy samo zpracovává odstavce a typografii.

Proto se u Texy obsahu nesmí současně aplikovat WordPress `wpautop` a `wptexturize`.

Pozastavení filtrů musí být omezené pouze na zpracování Texy obsahu a jejich původní stav musí být vždy obnoven.

Implementace: filtry se odpojí pro požadavek, který zobrazuje Texy příspěvek; ostatní obsah na stejné stránce dostane `wptexturize` a `wpautop` ručně (`Plugin::applyTypographyIfRemoved()`), aby nepřišel o odstavce.

## 7. Veřejné API

Veřejné API je určeno pro další pluginy a integrace.

Základní vstupní body jsou funkce:

```php
wp_texy_policy( array $context = [] ): WpTexy\Policy
wp_texy_render( string $source, array $context = [] ): string
```

Příklad:

```php
$html = wp_texy_render(
    $source,
    ['author_id' => $authorId]
);
```

`$context` přijímá `author_id`, `context` (`post`/`comment`), `locale` a volitelně `render_config` (`WpTexy\RenderConfig`). Bez `render_config` se použije nastavení pluginu.

Pokud není uveden autor, použije se nejpřísnější profil hosta.

API musí:

- přijímat zdrojový text;
- určit bezpečnostní profil;
- provést renderování;
- bezpečně ošetřit chyby;
- vrátit escapovaný zdroj, nikdy surové HTML.

### 7.1 Oznámení o načtení pluginu

WP Texy! oznamuje dostupnost veřejného API akcí:

`wp_texy_loaded`

Předává také konstantu:

`WP_TEXY_API_VERSION`

Ostatní pluginy mohou ověřit kompatibilitu podle verze API.

Verze API je nezávislá na verzi samotného pluginu.

## 8. Náhled Texyly

Náhled editoru musí používat stejnou serverovou bezpečnostní politiku jako publikovaný obsah.

REST endpoint **není** součástí WP Texy!. Transport, REST autentizaci, nonce a limitace řeší WP Texyla, která volá `wp_texy_render()` a `wp_texy_policy()`. WP Texy! tak zůstává funkční i bez editoru.

Požadavky na náhled:

- ověření oprávnění na straně WP Texyly;
- ochrana požadavku pomocí WordPress REST autentizace a nonce;
- validace vstupního textu;
- bezpečná práce s identitou upravovaného příspěvku;
- JSON odpověď;
- bezpečné chybové stavy;
- serverová kontrola konfigurace.

Klient nesmí určovat vlastní bezpečnostní politiku.

Server musí sám rozhodnout, jakou syntaxi a HTML může daný autor použít.

Náhled musí pracovat se stejným profilem jako následné publikované vykreslení.

## 9. Editor a konfigurace

WP Texy! poskytuje serverovou informaci o povolených možnostech.

Texyla ji používá pro přizpůsobení editoru.

Editor může například skrýt nebo zakázat tlačítka pro syntaxi, kterou autor nemá povolenou.

Tato informace slouží pouze pro uživatelské rozhraní.

Skutečné bezpečnostní ověření vždy provádí server.

## 10. Cache

Cache je optimalizace, nikoliv zdroj bezpečnostních rozhodnutí.

Výstup lze ukládat až po ověření renderovací pipeline.

Cache musí zohledňovat minimálně:

- identitu obsahu;
- změnu zdrojového textu;
- identitu a verzi bezpečnostního profilu;
- verzi renderovací konfigurace;
- verzi enginu, pokud ovlivňuje výstup.

Při změně obsahu, autora, profilu nebo globální politiky musí dojít k invalidaci odpovídající cache.

Cache nikdy nesmí způsobit, že návštěvník dostane HTML vytvořené podle oprávnění jiného autora.

## 11. Gutenberg a klasický editor

Cílové editorové prostředí je klasický editor s Texylou.

WP Texy! sám vypíná blokový editor (`use_block_editor_for_post_type`) i TinyMCE (`user_can_richedit`) pro nakonfigurované Texy post typy, takže zůstane holá `<textarea>` a Gutenberg nemůže Texy zdroj přepsat na bloky.

WP Texyla do tohoto prostředí přidává toolbar, dialogová okna a napojení na REST náhled.

## 12. Administrace

WP Texy! spravuje vlastní nastavení a bezpečnostní profily.

WP Texyla spravuje editorové rozhraní.

Označení příspěvku jako Texy je explicitní rozhodnutí autora nebo správce.

Změna příznaku nesmí sama o sobě zvýšit oprávnění autora.

Administrativní operace musí používat standardní WordPress kontroly oprávnění a nonce.

## 13. Uninstall

Při deaktivaci pluginu se žádná data nemažou.

Při úplném odinstalování plugin maže jen vlastní identifikátory:

- options `wp_texy_settings`, `wp_texy_cache_epoch`, `wp_texy_version`,
- post meta `_wp_texy`, `_wp_texy_policy`, `_wp_texy_html`, `_wp_texy_html_fingerprint`.

Na multisite `uninstall.php` projde všechny weby sítě (`switch_to_blog()`).

Obsah příspěvků se nesmí automaticky mazat ani převádět.

## 14. Testování a kvalita

Projekt používá PHP 8.4 a Texy 4.x.

Aktuální kontrola kvality:

- PHPStan level 8 + strict a deprecation rules;
- PHPUnit: 93 testů / 185 tvrzení (k 0.0.3);
- unit testy translatoru, profilů, rendereru, cache, politik, WP filtrů a KSES bypassu;
- integrační testy s reálným WordPressem zatím chybí (M6);
- testy REST endpointu nejsou součástí WP Texy! (endpoint patří WP Texyle).

Zvláštní pozornost musí být věnována rozdílu mezi:

- oprávněním autora;
- oprávněním aktuálního návštěvníka;
- povolenou Texy syntaxí;
- povoleným surovým HTML;
- povolenými URL.

## 15. Aktuální stav implementace

**Stav k 0.0.3 (2026-12-11).** Podrobný audit a odchylky: `ARCHITECTURE-AUDIT.md`.

### Hotové

- Základní struktura, Requirements a autoload.
- Veřejná akce `wp_texy_loaded`, funkce `wp_texy_policy()` a `wp_texy_render()`.
- Překladač WordPress konfigurace, profily `guest`/`author`/`trusted`, HTML a URL politika.
- Snapshot politiky u příspěvku, cache s otiskem a `FORMAT`.
- Příznak `_wp_texy`, zpracování `the_content` a `the_excerpt`, vypnutí editorů, metabox.
- KSES bypass jen pro Texy příspěvek s nonce vázaným na příspěvek.
- Nastavení, export/import, reset, admin stránka, WP-CLI cache.
- 93 testů, PHPStan level 8.

### Zbývá

- M4: výpisy, RSS, komentáře, popisy termínů.
- M5: konfigurace pro Texylu (`allowedSyntax`, locale, vlastní syntaxe), filtr `wp_texy_policy` (jen zúžení), `wp_texy_grants`.
- M6: integrační testy s WordPressem, CI, release.
- Rozhodnutí: výchozí Texy post typy vs. Gutenberg, odebrání typu a `_wp_texy`, snapshot vs. změna práv.
- Druhý `wp_kses` pro guest/author jako defense-in-depth (D4.4).

## 16. Doporučené pořadí dalšího vývoje

1. M4 – výpisy, RSS a komentáře.
2. M5 – konfigurace pro Texylu.
3. M6 – integrační testy, CI a release.
4. Rozhodnutí o limitech a druhý `wp_kses`.

---

## Závěrečné architektonické rozhodnutí

**Koncepce WP Texy! se nepřepracovává.**

Zachovává se oddělení engine, WordPress integrace a editoru.

WP Texy! je samostatný základ pro zpracování Texy obsahu ve WordPressu. Texyla je samostatný editor a WP Texyla zajišťuje jejich propojení.

Bezpečnostní politika je odpovědností serveru. Editor ji pouze respektuje a přizpůsobuje jí své rozhraní.

Tento dokument slouží jako výchozí architektonická smlouva pro další vývoj. Pokud se některé rozhodnutí změní, musí se změna promítnout také do dokumentace.