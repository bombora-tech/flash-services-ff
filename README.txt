=== Flash Services API ===
Contributors: kopka
Donate link: https://nive.sk
Tags: woocommerce, wms, shipping, parcelshop, bundle
Requires at least: 5.8
Tested up to: 6.5
Requires PHP: 7.4
Stable tag: 1.4.7
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

WooCommerce napojenie na Flash WMS/Stockisimo API pre odosielanie objednavok, produktov a synchronizaciu stavov zasielok.

== Description ==

Flash Services API prepaja WooCommerce s Flash WMS/Stockisimo API.

Plugin riesi:

* odoslanie objednavky do WMS pri stave `processing`,
* rucne odoslanie vybranych objednavok z administracie,
* rucne odoslanie vybranych produktov do WMS,
* mapovanie WooCommerce doprav na dopravne typy z WMS,
* odoslanie ID vydajneho miesta ako `shipping_extern_id`,
* podporu PPL Parcelshop, GLS, DPD a Packeta/Zasilkovna pickup ID,
* volitelny export vybranych bundle produktov ako hlavny bundle produkt,
* REST endpoint pre externu synchronizaciu stavov objednavok z WMS,
* podporu WooCommerce HPOS pre vlastne meta data objednavok,
* zobrazenie viacerych sledovacich cisel v administracii a e-maile `Na ceste`.

== Installation ==

1. Nahrajte plugin do `wp-content/plugins/flash-services2`.
2. Aktivujte plugin vo WordPress administracii.
3. Skontrolujte, ze je aktivny WooCommerce.
4. Otvorte `WooCommerce > Nastavenia > Flash Shipping`.
5. Vyplnte API Token, API Secret a pripadne zapnite Dev mod.
6. Kliknite na `Synchronizovat dopravy`, aby sa nacitali dopravne typy z WMS.
7. Pri kazdej WooCommerce doprave vyberte zodpovedajuci WMS dopravny typ.

== Nastavenia ==

= API Token a API Secret =

Pouzivaju sa pri komunikacii s WMS API. Pre REST synchronizaciu je vhodne nastavit samostatny `Sync Secret`.

= Sync Secret =

Samostatny secret pre externu synchronizaciu objednavok. Odporucana hlavicka je `X-Flash-Sync-Secret`.

Po prechode externeho volania na tuto hlavicku vypnite nastavenia `Povolit prihlasenie v URL` a `Povolit WMS udaje pre sync`.

= Tracking v e-mailoch =

Do bezneho WordPress obsahu alebo textoveho elementu vo VillaTheme WooCommerce Email Template Customizer mozete vlozit:

`[flash_services_tracking]`

Vo VillaTheme funguje aj placeholder:

`{flash_services_tracking}`

Obe moznosti vypisu vsetky sledovacie cisla aktualnej objednavky ako odkazy. Ak sablona obsahuje aj WC Hook `woocommerce_email_order_meta`, pouzite iba jednu z tychto moznosti, aby sa tracking nevypisal dvakrat.

= Dev mod =

Pri zapnutom Dev mode plugin pouziva demo Stockisimo API. Pri vypnutom mode pouziva produkcne API.

= Prefix objednavky =

Prefix sa prida pred cislo objednavky odosielane do WMS.

= Mapovanie doprav =

Po synchronizacii doprav z WMS sa pri kazdej WooCommerce doprave vyberie WMS dopravny typ.

= ID vydajneho miesta =

Najprv v nastaveni `Dopravy s vydajnym miestom` vyberte WooCommerce dopravy, pri ktorych sa ma posielat `shipping_extern_id`.

Iba pre vybrane dopravy sa zobrazi pole pre meta kluce, z ktorych sa ma citat pickup/parcelshop ID. Klucov moze byt viac, oddeluju sa ciarkou, bodkociarkou alebo medzerou.

Pod polom sa zobrazuju zname kluce pre konkretnu dopravnu metodu a kluce najdene v poslednych objednavkach s rovnakou dopravou. Kliknutim na navrhnuty kluc sa doplni do pola.

Plugin hlada hodnotu najprv v meta datach shipping polozky objednavky, potom cez WooCommerce order meta API a nakoniec cez legacy `get_post_meta()` pre kompatibilitu s dopravnymi pluginmi. Ak doprava nie je vybrana v zozname `Dopravy s vydajnym miestom`, `shipping_extern_id` sa pre nu neposiela.

Pre PPL Parcelshop su prednastavene bezne kluce:

* `_ppl_id`
* `ppl_id`
* `_ppl_data`
* `ppl_data`
* `ppl_parcelshop_id`
* `_ppl_parcelshop_id`
* `ppl_parcel_shop_id`
* `_ppl_parcel_shop_id`
* `ppl_pickup_id`
* `_ppl_pickup_id`
* `parcelshop_id`
* `_parcelshop_id`
* `pickup_id`
* `_pickup_id`
* `pickup_point_id`
* `_pickup_point_id`

Hodnota sa do WMS odosiela ako `shipping_extern_id`.

== Bundle produkty ==

V nastaveniach je pole `Bundle produkty posielat ako hlavny produkt`.

Ak je bundle produkt v zozname:

* do WMS sa odosle samotny bundle produkt,
* jeho polozky sa v exporte objednavky preskocia,
* pri WPML prekladoch sa vybrany produkt normalizuje na produkt v hlavnom jazyku.

Ak bundle produkt nie je v zozname:

* zachova sa povodne spravanie,
* bundle parent sa neposiela,
* do WMS sa odoslu jednotlive polozky bundle produktu.

== REST sync endpoint ==

Endpoint:

`/wp-json/flash-sync/v1/orders/`

Parametre:

* `limit` - pocet objednavok v davke, minimum 1, maximum 50, predvolene 20.
* `page` - stranka davky, minimum 1.
* `run_id` - identifikator stabilneho snapshotu; pri dalsej davke sa prevezme z `next_url`.

Autorizacia:

* prihlaseny pouzivatel s pravom `manage_woocommerce`,
* odporucana hlavicka `X-Flash-Sync-Secret`, alebo
* legacy hlavicky `X-ApiToken` a `X-ApiSecret`, ak su povolene v nastaveniach.

Pre spatnu kompatibilitu moze endpoint podporovat aj query parametre, ale iba ked je zapnute nastavenie `Povolit prihlasenie v URL`. Prihlasovacie udaje v URL sa neodporucaju.

== Logging ==

API chyby sa zapisuju cez WooCommerce logger so zdrojom `flash-services`.

Logy najdete v administracii:

`WooCommerce > Status > Logs`

Plugin neloguje API tokeny, API secret, Sync Secret ani telo chybovej odpovede. Pri chybach uklada iba technicke info ako endpoint, HTTP status, velkost odpovede, cislo objednavky alebo kod produktu.

== Hooks ==

Plugin ponuka filtre pre upravu spravania bez zasahu do jadra pluginu:

* `flash_services_pickup_external_id`
* `flash_services_pickup_external_id_enabled`
* `flash_services_pickup_external_id_meta_keys`
* `flash_services_bundle_parent_product_ids`
* `flash_services_order_item_is_selected_bundle_child`
* `flash_services_log_successful_requests`
* `flash_services_tracking_carrier`
* `flash_services_should_render_tracking_in_email`

== Sklad WMS vs. web ==

Stránka `Flash WMS > Sklad WMS vs. web` porovnává pro každé SKU sklad na webu s množstvím ve WMS
(`GET /item/stock/`): dostupné, rezervováno a celkem. Rozdíl = sklad na webu − WMS dostupné.

* Výchozí filtr ukazuje jen problémy: rozdíl, SKU chybí ve WMS, položka jen ve WMS, produkt bez SKU.
* Produkty se berou v hlavním jazyce WPML (jednoduché produkty a varianty). Virtuální produkty se přeskakují,
  bundle jen pokud je v nastavení „Bundle produkty posielat ako hlavny produkt“.
* Data z WMS se drží 10 minut v cache, tlačítko „Načíst znovu z WMS“ je obnoví.
* Export CSV (středník, UTF-8) otevřete přímo v Excelu.
* Stránka je jen pro čtení – nic nemění na webu ani ve WMS.

== Manualne testovanie ==

Manualny testovaci checklist je v subore `TESTING.md`.

== Aktualizace z GitHubu ==

Plugin kontroluje nové verze v repozitáři `bombora-tech/flash-services-ff`
(knihovna Plugin Update Checker v6 ve složce `lib/plugin-update-checker`).
Nová verze se zobrazí v `WooCommerce > Nastavení > Flash Shipping > Aktualizace`, v `Pluginy` i v `Nástěnka > Aktualizace`
a instaluje se ručně tlačítkem „Aktualizovat“.
Nic se neinstaluje automaticky.

Vydání nové verze:

1. Zvyšte `Version:` v hlavičce `flash-services.php`, konstantu `FLASH_SERVICES_VERSION` a `Stable tag` v tomto souboru.
2. Doplňte changelog níže.
3. Změny slučte do větve `main`. Tím je verze vydaná – weby ji nabídnou k aktualizaci.

Updater bere verzi z hlavičky pluginu ve větvi `main` (od 1.4.7 výhradně – GitHub Releases a tagy se ignorují).

WordPress kontroluje aktualizace zhruba každých 12 hodin. Okamžitě lze zkontrolovat odkazem
„Zkontrolovat aktualizace“ u pluginu na stránce Pluginy.

GitHub bez tokenu povoluje 60 dotazů za hodinu z jedné IP adresy (na sdíleném hostingu ji sdílí víc webů).
Při chybě „Could not retrieve version information“ / HTTP 403 přidejte do `wp-config.php` token
(fine-grained, jen repozitář `bombora-tech/flash-services-ff`, oprávnění Contents: Read-only).
Token je nutný i při přepnutí repozitáře na soukromý:

`define( 'FLASH_SERVICES_GITHUB_TOKEN', 'github_pat_...' );`

Složka pluginu na serveru (např. `flash-services2`) se při aktualizaci zachová.

== Changelog ==

= 1.4.7 =
* Kontrola aktualizací se ptá jen na větev `main` (méně dotazů na GitHub API).
* Panel Aktualizace ukazuje skutečnou chybu z GitHubu (např. HTTP 403 – limit dotazů) s radou, co dělat.

= 1.4.6 =
* Položka „Flash WMS“ s ikonou v levém menu pod WooCommerce: Nastavení, Sklad WMS vs. web, Aktualizace. Stránka skladu se přesunula z menu WooCommerce (adresa zůstává stejná).
* V seznamu pluginů odkazy „Nastavení“ a „Sklad WMS“.

= 1.4.5 =
* Opětovné odeslání objednávky: když po doručení nebo vrácení objednávku znovu otevřete (např. Zpracovává se), synchronizace ji podle původní výdejky už nepřepne zpět. Sama najde novou výdejku `číslo-2` … `číslo-9` a dál sleduje ji (poznámka v objednávce). Dokud nová výdejka ve WMS není, stav se nemění a v rámečku Flash WMS je upozornění.
* Rámeček Flash WMS: pole „Číslo ve WMS“ – výdejku lze nastavit i ručně (uloží se tlačítkem Aktualizovat, zapíše se poznámka).
* Funguje i pro objednávky doručené nebo vrácené před touto verzí: rozhoduje ruční změna stavu z Dokončeno / Vráceno na sklad zpět do rozpracovaného stavu.

= 1.4.4 =
* Rámeček Flash WMS v detailu objednávky je v levém sloupci pod Zákazníkem.
* Tlačítko „Synchronizovat všechny teď“ v `Flash Shipping > API` – jednorázová synchronizace všech rozpracovaných objednávek (běží na pozadí, zhruba do minuty).

= 1.4.3 =
* Plugin už neregistruje stav „Vráceno na sklad“ ani jeho hromadnou akci a barvu – stav spravuje web (snippet) stejně jako ostatní vlastní stavy. Plugin ho jen nastavuje při synchronizaci podle volby „Stav po vrácení“ (výchozí `wc-vraceno-na-sklad`).

= 1.4.2 =
* Automatická synchronizace stavů objednávek z WMS každých 15 minut (Action Scheduler), nezávisle na externím volání endpointu. Lze vypnout v `Flash Shipping > API`.
* Kontrolují se všechny rozpracované objednávky (Zpracovává se, Zabaleno, Na cestě, K vyzvednutí) bez časového omezení. Doručené a vrácené objednávky z fronty vypadnou, takže na každou otevřenou objednávku dojde řada v každém běhu.
* Pravidla (jen dopředu): WMS „Hotovo“ (`ok`) → Zabaleno; převzetí dopravcem (`arr`, `pfd`, `dep`, `rfp`, `att`, `cus`) → Na cestě; doručeno (`del`) → stav z nastavení (výchozí Dokončeno); odmítnuto/vráceno (`rej`, `pb`, `ret`, `rpa`) → stav z nastavení (výchozí Vráceno na sklad). `rpd` (dopravce má jen data) a `can` stav nemění.
* Synchronizace už nikdy nenastavuje Vráceno (refunded).
* V detailu objednávky: poslední stav z WMS, čas synchronizace, chyba a tlačítko „Synchronizovat z WMS“.

= 1.4.1 =
* Testovací verze pro ověření aktualizace z GitHubu (bez změn kódu).

= 1.4 =
* Kontrola aktualizací z GitHubu (Plugin Update Checker v6) – ruční aktualizace z administrace WordPressu.
* Záložka `Flash Shipping > Aktualizace`: nainstalovaná a nejnovější verze, tlačítka „Zkontrolovat aktualizace“ a „Aktualizovat“.
* Stránka `Flash WMS > Sklad WMS vs. web` – porovnání skladu ve WMS a na webu, export CSV.
* Odstraněny neexistující kódy stavů doručení `rdp` a `rfd`.

= 1.3 =
* Pridana podpora PPL Parcelshop ID cez `shipping_extern_id`.
* Pridane admin mapovanie meta klucov pre ID vydajneho miesta.
* Pridany vyber bundle produktov, ktore sa maju odosielat ako samotny bundle.
* Refaktor exportu objednavky do samostatnych helperov/resolverov.
* Pridany WooCommerce logging API chyb.
* Upraveny REST sync endpoint a dokumentacia.
* Pridana HPOS kompatibilita vlastnych order meta dat.
* Synchronizacia pouziva stabilny snapshot a nevracia objednavky do starsieho stavu.
* Pridany samostatny Sync Secret, zamok synchronizacie a bezpecnejsie logovanie.
* Opravena fakturacna adresa, vlastne cisla objednavok a SKU variacii.
* Pridana podpora viacerych sledovacich cisel a odkazov na dopravcov.

= 1.2 =
* Povodna verzia pluginu pred refaktorom.
