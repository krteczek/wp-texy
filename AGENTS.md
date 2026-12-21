WP Texy! — Instrukce pro AI a vývojové agenty

Projekt: WP Texy!
Repozitář: "krteczek/wp-texy"
Hlavní větev: "main"
Jazyk komunikace: čeština
Dokument: závazná pravidla pro AI asistenty, programovací agenty a automatizované vývojové nástroje

---

1. Základní pravidla práce

Pracuješ na projektu WP Texy!, WordPress pluginu využívajícím knihovnu Texy!.

Dodržuj následující pravidla:

1. Nikdy nepředpokládej, že znáš aktuální stav projektu z předchozí konverzace.
2. Před každou prací prozkoumej aktuální stav repozitáře.
3. Ověř aktivní větev, aktuální commit a případné necommitnuté změny.
4. Vycházej výhradně z aktuálního zdrojového kódu, testů, konfigurace a dokumentace.
5. Nevymýšlej existující funkce, třídy, metody ani API.
6. Pokud něco nemůžeš ověřit, výslovně to uveď.
7. Rozlišuj skutečné chyby, bezpečnostní problémy, záměrný návrh, falešné poplachy a neověřené hypotézy.
8. Neprováděj změny mimo rozsah zadaného úkolu.
9. Bez výslovného požadavku uživatele neprováděj commit, push ani jiné nevratné operace.
10. Při opravách zachovávej existující architekturu a veřejné API, pokud zadání výslovně nepožaduje jejich změnu.

Zásada: Nejdříve pochopit, potom navrhnout, následně ověřit a teprve poté měnit.

2. WordPress – povinná verze a aktualizace

WP Texy! je určen pro aktuální generaci WordPressu 7.x.

Podporovaná platforma

- Minimální deklarovaná verze: WordPress 7.0.
- Cílová platforma: aktuální stabilní vydání WordPressu 7.x.
- Podporované jsou pouze hlavní verze 7; beta a RC řady 7 jsou akceptované.
- Starší hlavní verze WordPressu nejsou podporovány.
- Hlavní verze 8 a novější jsou také odmítnuté (fail closed), dokud projekt tuto řadu výslovně nepodpoří.
- Kompatibilitu se zastaralými verzemi není nutné zachovávat.
- Uživatelé musí udržovat WordPress aktualizovaný na aktuální podporované vydání 7.x.

WordPress 7.0 je minimální technická hranice, nikoliv důvod udržovat kompatibilitu se zastaralými instalacemi.

Povinnost při každé změně

Každá nová oprava, úprava nebo rozšíření musí být posuzováno také z hlediska aktuálního WordPressu 7.x.

Agent musí:

1. Ověřit aktuální stabilní vydání WordPressu.
2. Prověřit použité WordPress API a jeho aktuální doporučené použití.
3. Ověřit, zda změna nevyužívá zastaralé nebo odstraněné API.
4. Ověřit kompatibilitu s aktuální stabilní verzí.
5. Aktualizovat integrační testy, pokud změna ovlivňuje WordPress integraci.
6. Udržovat údaj "Tested up to" podle skutečně otestované verze.

Není cílem testovat a podporovat historické verze WordPressu.

Metadata pluginu

Kontroluj zejména:

- "Requires at least: 7.0"
- "Requires PHP: 8.4"
- "Tested up to": skutečně ověřená verze WordPressu.

Deklarace verze v hlavičce pluginu musí odpovídat dokumentaci a skutečnému stavu projektu.

3. PHP a závislosti

Závazné technologické požadavky:

- PHP >= 8.4
- "texy/texy" ^4.0
- PHPUnit 13
- PHPStan 2
- Composer 2

Nepřidávej podporu starších verzí PHP jen kvůli zpětné kompatibilitě.

Nepřidávej zbytečné závislosti. Každá nová závislost musí mít konkrétní odůvodnění.

Změny závislostí musí respektovat Composer a "composer.lock".

Texy! je samostatný projekt Davida Grudla. Není vlastnictvím autora WP Texy!. Neupravuj jeho zdrojový kód jako součást WP Texy! a nevydávej jeho rozhodnutí za rozhodnutí autora pluginu.

4. Architektura WP Texy!

Zachovávej oddělení odpovědností jednotlivých částí.

Důležité komponenty:

- "Renderer" – vykreslování obsahu pomocí Texy.
- "Policy" – bezpečnostní pravidla a oprávnění.
- "Profiles" – profily konfigurace.
- "Settings" – nastavení pluginu.
- "WpToTexyConfigTranslator" – převod oprávnění WordPressu do konfigurace Texy.

Přesný koncepční název překladače je:

"wp_to_texy_config_translator"

Nesměšuj odpovědnosti WordPress adaptéru, bezpečnostní politiky a samotného vykreslování.

Pokud navrhuješ architektonickou změnu, nejprve popiš její důvod, dopad a alternativy. Neměň architekturu pouze kvůli estetickým preferencím.

5. Bezpečnostní pravidla

Bezpečnost je zásadní součástí projektu.

Oprávnění a důvěryhodnost obsahu

- Bezpečnostní politika se odvozuje od autora obsahu, nikoliv od návštěvníka.
- Oprávnění návštěvníka nesmí zvýšit důvěryhodnost cizího obsahu.
- Rozlišuj guest, author a trusted.
- Historický snapshot oprávnění nesmí zachovat práva, která už autor aktuálně nemá.
- Starý snapshot musí být kontrolován jako podmnožina aktuálních oprávnění.

KSES

- Nikdy nevypínej KSES globálně.
- Případné omezení KSES musí být úzce vázané na konkrétní ověřený požadavek.
- Kontroluj oprávnění, nonce a identitu obsahu.
- Nepřidávej výjimky, které by rozšířily důvěru nad rámec konkrétního požadavku.

REST a náhled

REST náhled musí respektovat:

- nonce,
- oprávnění,
- validaci vstupů,
- profil autora obsahu,
- skutečnou identitu obsahu.

Nikdy nepřebírej "author_id" od klienta jako autoritativní údaj.

Chyby vykreslování

Pokud vykreslování selže, bezpečný fallback je escapovaný původní zdroj.

Nikdy nevypisuj neověřený HTML obsah jako bezpečný výsledek jen proto, že nastala chyba.

Ověřování identity obsahu

Při kontrole, zda obsah skutečně pochází z příspěvku, nepoužívej pouhou shodu prefixu nebo jinou nedostatečnou heuristiku.

Ověřený řetězec musí být totožný s řetězcem, který se následně zpracovává.

Nikdy neodstraňuj z kandidáta nebezpečné části pouze pro účely kontroly a následně nevykresluj původní, neověřený řetězec.

Výjimky pro archivní obsah musí být přesně omezené a nesmějí umožnit předání podvrženého obsahu do Texy.

6. Cache

Při práci s cache vždy zkoumej všechny související čtecí a zapisovací cesty.

Důležitá je konzistence uloženého HTML a jeho fingerprintu.

Při analýze souběžných požadavků rozlišuj:

- teoretickou možnost race condition,
- doložený problém,
- reprodukovatelnou chybu.

Neprezentuj neověřenou hypotézu jako potvrzenou zranitelnost.

7. Testování a CI

CI je povinnou součástí vývoje.

Aktuální CI zahrnuje:

- PHPUnit,
- PHPStan,
- Composer validate,
- WordPress integrační testy,
- sestavení ZIP balíčku,
- kontrolu struktury balíčku,
- kontrolu deterministického sestavení,
- ověření chování při chybě sestavení a přejmenování,
- kontrolu instalovatelnosti výsledného balíčku.

Jednotkové testy a PHPStan běží na PHP 8.4, 8.5 a 8.6, integrační testy pinovaně proti WordPressu 7.0 (minimum) a 7.2 (tested up to) — nikdy proti nepinované nejnovější verzi. Release workflow publikuje až po úspěšném doběhnutí celého CI (reusable workflow, `needs`).

WordPress testování

Integrační testy musí odpovídat aktuální podporované platformě WordPress 7.x.

Při každé změně, která ovlivňuje WordPress API, hooky, filtry, REST, administraci, oprávnění nebo vykreslování, musí agent posoudit a podle potřeby doplnit integrační testy.

Povinnost před dokončením práce

Agent musí ověřit relevantní testy a uvést jejich skutečné výsledky.

Nikdy netvrď, že testy prošly, pokud nebyly skutečně spuštěny nebo ověřeny v CI.

Pokud některý test nebylo možné spustit, uveď přesně který a proč.

Zelené CI je důležitý důkaz, nikoliv automatická záruka absence všech chyb.

8. Produkční balíček

Produkční ZIP je samostatný výstup projektu.

Při změnách sestavení kontroluj:

- obsah balíčku,
- přítomnost potřebných souborů,
- nepřítomnost vývojových souborů a zbytečných závislostí,
- správnou strukturu WordPress pluginu,
- reprodukovatelnost sestavení,
- zachování původního balíčku při neúspěšném sestavení.

Vývojové závislosti nesmějí být bezdůvodně přenášeny do produkčního balíčku.

9. Pravidla pro bezpečnostní audity

Při auditu postupuj systematicky.

Každý nález musí obsahovat:

1. Konkrétní soubor a místo v kódu.
2. Popis skutečného chování.
3. Podmínky, za kterých problém vzniká.
4. Reálný dopad.
5. Možnost reprodukce nebo důkaz.
6. Závažnost.
7. Návrh opravy, pokud je znám.

Používej jasné rozlišení:

- Potvrzená chyba – doložený problém.
- Bezpečnostní nález – doložená bezpečnostní slabina.
- Hypotéza k ověření – možný problém bez dostatečného důkazu.
- Falešný poplach – zdánlivý problém, který vysvětluje existující ochrana.
- Záměrný návrh – chování odpovídající architektuře projektu.

Nepovažuj každý neobvyklý kus kódu za chybu.

Při kontrole opravy vždy ověř také to, zda oprava nezavedla novou bezpečnostní mezeru.

10. Pravidla pro změny zdrojového kódu

Před úpravou:

- zjisti, jak je současná funkčnost realizována;
- projdi související třídy a testy;
- ověř návaznosti;
- určete rozsah změny;
- zvaž dopad na bezpečnost a kompatibilitu.

Při úpravě:

- zachovávej konzistentní styl;
- nevytvářej zbytečné abstrakce;
- neopakuj existující logiku;
- nepřidávej nevyžádané funkce;
- neodstraňuj existující ochrany bez důkazu, že jsou nadbytečné;
- aktualizuj dokumentaci a testy podle dopadu změny.

Po úpravě:

- zkontroluj diff;
- spusť relevantní testy;
- ověř PHPStan;
- ověř Composer;
- zkontroluj WordPress 7.x kompatibilitu;
- ověř, že změna neovlivnila produkční balíček.

11. Komunikace a výstupy agenta

Komunikuj česky.

Výstup musí být konkrétní a ověřitelný.

Při dokončení úkolu uveď:

- co bylo provedeno;
- které soubory byly změněny;
- jaký byl důvod změn;
- jaké testy byly spuštěny;
- jak dopadly;
- jaká omezení nebo neověřené skutečnosti zůstávají.

Pokud jsi pouze analyzoval, výslovně uveď, že nebyly provedeny žádné změny.

Pokud zadání není jednoznačné, polož jednu konkrétní otázku namísto domýšlení požadovaného chování.

Neskrývej chyby, neúspěšné testy ani nejistotu.

12. Co agent nesmí dělat

- Nepracovat podle zastaralé kopie repozitáře.
- Nepředstírat ověření, které neproběhlo.
- Nepřidávat podporu starých verzí WordPressu.
- Nezachovávat kompatibilitu se starým PHP.
- Nevypínat bezpečnostní ochrany globálně.
- Nepřebírat autoritu od klienta.
- Nevykreslovat neověřený obsah jako důvěryhodný.
- Neprovádět nevyžádané refaktoringy.
- Neměnit veřejné API bez důvodu.
- Neprovádět commit nebo push bez požadavku.
- Nezaměňovat projekt Texy! Davida Grudla za projekt WP Texy!.

---

Závěrečné pravidlo

WP Texy! se vyvíjí pro aktuální WordPress 7.x a PHP 8.4+.

Každá nová změna musí být posuzována s ohledem na aktuální WordPress, bezpečnost, architekturu a testovatelnost.

Neudržujeme minulost. Vyvíjíme aktuální, bezpečný a dlouhodobě udržitelný plugin.

Pokud si nejsi jistý, nejprve ověř skutečný stav. Nikdy nenahrazuj důkaz domněnkou.