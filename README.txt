=== Flash Services API ===
Contributors: kopka, bombora-tech
Tags: woocommerce, wms, shipping, parcelshop, bundle
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 11.4
Stable tag: 1.11.0
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Napojení WooCommerce na Flash WMS / Stockisimo API: odesílání objednávek a produktů, synchronizace stavů zásilek.

== Popis ==

Plugin propojuje WooCommerce s Flash WMS (Stockisimo API v3):

* odeslání objednávky do WMS při stavu Zpracovává se – na pozadí, s opakováním při výpadku WMS,
* ruční odeslání vybraných objednávek (Objednávky → Hromadné akce → Odeslat do WMS),
* ruční odeslání vybraných produktů včetně EAN (Produkty → Hromadné akce → Odeslat do WMS),
* mapování doprav WooCommerce na typy doprav ve WMS,
* odeslání ID výdejního místa jako `shipping_extern_id` (PPL Parcelshop, GLS, DPD, Packeta/Zásilkovna),
* volitelné odesílání vybraných balíčků jako jednoho produktu,
* automatická synchronizace stavů objednávek z WMS (Zabaleno, Na cestě, doručeno, vráceno),
* sledovací čísla v administraci a v e-mailu Na cestě,
* porovnání skladu WMS a webu, kontrola aktualizací z GitHubu,
* kompatibilita s WooCommerce HPOS.

== Instalace ==

1. Nahrajte plugin do `wp-content/plugins/` (na zgruzie.cz složka `flash-services`).
2. Aktivujte plugin (musí být aktivní WooCommerce).
3. Otevřete `Flash WMS > Nastavení > Připojení`, vyplňte API Token a API Secret, uložte a klikněte na „Otestovat připojení“.
4. V sekci Dopravy klikněte na „Načíst typy doprav z WMS“ a ke každé dopravě WooCommerce vyberte typ dopravy z WMS.
5. Stav napojení najdete kdykoli v `Flash WMS > Přehled`.

== Nastavení ==

= API Token a API Secret =

Slouží ke komunikaci s API WMS. Pro externí volání synchronizačního endpointu nastavte samostatný `Sync Secret`.

= Sync Secret =

Samostatný secret pro externí synchronizaci, posílá se v hlavičce `X-Flash-Sync-Secret`.
Po přechodu externího volání na tuto hlavičku vypněte „Povolit přihlášení v URL“ a „Povolit údaje WMS pro synchronizaci“.

= E-mail pro upozornění =

Kam přijde e-mail, když se objednávku nepodaří odeslat do WMS ani po opakovaných pokusech. Prázdné = e-mail administrátora.

= Dev režim =

Zapnutý: demo API Stockisimo. Vypnutý: produkční API.

= Prefix objednávky =

Přidá se jen před ID starších objednávek. Objednávka s číslem z modulu Číslování objednávek (Bombora Manager) jde do WMS přesně pod tímto číslem.

= ID výdejního místa =

V nastavení „Dopravy s výdejním místem“ vyberte dopravy, u kterých se má posílat `shipping_extern_id`.
Jen u nich se zobrazí pole pro meta klíče, ze kterých se ID čte (více klíčů oddělte čárkou, středníkem nebo mezerou).
Pod polem jsou známé klíče dané dopravy a klíče nalezené v posledních objednávkách – kliknutím se doplní.

Hodnota se hledá v meta datech položky dopravy, pak v meta datech objednávky a nakonec přes `get_post_meta()`.
Pro PPL Parcelshop jsou předvyplněné běžné klíče (`_ppl_id`, `ppl_parcelshop_id`, `pickup_id`, `pickup_point_id` a další).

= Sledovací čísla v e-mailech =

Do textového prvku šablony (VillaTheme Email Template Customizer) vložte `[flash_services_tracking]` nebo `{flash_services_tracking}`.
Pokud šablona obsahuje i hook `woocommerce_email_order_meta`, použijte jen jednu možnost, jinak se tracking vypíše dvakrát.

== Odesílání objednávek ==

* Při přechodu do stavu Zpracovává se se objednávka zařadí do plánovače WooCommerce (Action Scheduler) a odešle se na pozadí – zákazník na děkovací stránce nečeká na WMS.
* Když WMS neodpovídá (restart, výpadek, HTTP 5xx, vypršení spojení), odeslání se zopakuje za 2, 10, 30, 60 a 180 minut (celkem 6 pokusů). Každý neúspěch se zapíše do poznámky objednávky.
* Chyba v datech (např. chybí doprava nebo SKU) se neopakuje – rovnou poznámka a e-mail.
* Po posledním neúspěchu: poznámka „objednávka NEBYLA odeslána do WMS“ a e-mail na adresu z nastavení.
* Pokud výdejka ve WMS už existuje (HTTP 409, nebo odpověď nedorazila kvůli vypršení času), objednávka se označí jako odeslaná a nepošle se dvakrát.
* Rámeček Flash WMS v detailu objednávky ukazuje, zda je objednávka odeslaná, případně poslední chybu.
* Ruční odeslání: Objednávky → označit → Hromadné akce → „Odeslat do WMS“. Objednávka označená jako odeslaná se nejdřív ověří ve WMS a pošle se znovu jen tehdy, když tam chybí.
* Automaticky se každá objednávka pošle jen jednou. Když ji ve WMS smažete, sama se tam nevrátí – pošlete ji ručně, až bude potřeba.
* Sloupec WMS v seznamu objednávek: zelená fajfka = ve WMS, oranžová vlaječka = zásilka DPD nejspíš čeká na výdejním místě, oranžový křížek = byla odeslaná, ale ve WMS teď není, červený vykřičník = odeslání selhalo, hodiny = čeká na odeslání, pomlčka = neodesláno. Číslo -2, -3… vedle ikony = objednávka byla odeslaná znovu, ikona platí pro tuto poslední výdejku. Podrobnosti se ukážou po najetí myší. Stav odpovídá poslední kontrole (každých 15 minut).

== Odesílání produktů ==

Produkty → označit → Hromadné akce → „Odeslat do WMS“.

* Do WMS se posílá kód (SKU) a název (`POST item/`), EAN zvlášť přes `POST item/add-ean/`.
* EAN se bere z pole WooCommerce „GTIN, UPC, EAN nebo ISBN“ (záložní pole `_gtin_schema_code`). Posílá se jen platný kód s 8–14 číslicemi.
* Produkt, který už ve WMS je (HTTP 409), se neoznačí jako chyba – jen se doplní EAN.
* Variabilní produkt se pošle jako jednotlivé varianty (objednávky používají SKU varianty). Překlady WPML se převedou na produkt v hlavním jazyce.
* Výsledek pro každý produkt (založeno / už existuje / chyba + stav EAN) se ukáže nad seznamem produktů.

== Balíčky ==

V nastavení „Balíčky posílat jako jeden produkt“:

* balíček v seznamu se do WMS pošle jako jeden produkt a jeho položky se v objednávce přeskočí (překlady WPML se převedou na hlavní jazyk),
* balíček mimo seznam se neposílá, do WMS jdou jeho jednotlivé položky.

= Při nedostatku balení posílat po kusech =

Volitelné (Flash WMS > Nastavení > Objednávky). Před odesláním objednávky plugin zjistí ve WMS množství „dostupné“
u balení ze seznamu a u jeho obsahu. Příklad – 3× balení Kazbegi Hrušková limonáda 20 × 0,5 l:

* 3 a více balení skladem → 3× balení (jako bez volby),
* 2 balení a aspoň 20 kusů → 2× balení + 20× limonáda,
* 0 balení a aspoň 60 kusů → 60× limonáda,
* nestačí balení ani kusy → 3× balení (jako bez volby).

Kusy objednané zvlášť ve stejné objednávce se odečtou. Rozdělení se zapíše do poznámky objednávky.
Když WMS stav skladu nevrátí, objednávka se odešle později (opakování jako při výpadku), ne naslepo.

== Synchronizace stavů ==

Automaticky každých 15 minut (lze vypnout), jednorázově tlačítkem „Synchronizovat všechny teď“ nebo u objednávky tlačítkem „Synchronizovat z WMS“.
Externí endpoint `/wp-json/flash-sync/v1/orders/` (parametry `limit` 1–50, `page`, `run_id`) funguje dál; autorizace: uživatel s právem `manage_woocommerce`, hlavička `X-Flash-Sync-Secret`, případně starší `X-ApiToken` + `X-ApiSecret`.

== Logy ==

Chyby API se zapisují do `WooCommerce > Stav > Protokoly` (zdroj `flash-services`), včetně HTTP kódu a chybové hlášky WMS (`msg`).
Tokeny ani secrety se nelogují.

== Filtry ==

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
  balíčky jen pokud jsou v nastavení „Balíčky posílat jako jeden produkt“.
* Data z WMS se drží 10 minut v cache, tlačítko „Načíst znovu z WMS“ je obnoví.
* Export CSV (středník, UTF-8) otevřete přímo v Excelu.
* Stránka je jen pro čtení – nic nemění na webu ani ve WMS.

== Ruční testování ==

Kontrolní seznam je v souboru `TESTING.md`.

== Aktualizace z GitHubu ==

Plugin kontroluje nové verze v repozitáři `bombora-tech/flash-services-ff`
(knihovna Plugin Update Checker v6 ve složce `lib/plugin-update-checker`).
Nová verze se zobrazí v `Flash WMS > Aktualizace`, v `Pluginy` i v `Nástěnka > Aktualizace`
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

= 1.11.0 =
* Velkoobchod (Bombora B2B Agent): dopravce se vybírá u objednávky. Když doprava nemá v nastavení přiřazený typ z WMS (obecná „Doprava“), objednávka počká, v rámečku Flash WMS vyberete dopravce a kliknete na „Odeslat do WMS“. Dřív to plugin hlásil jako chybu a e-mail opakoval po 6 hodinách; teď přijde jedno upozornění.
* Ostatních e-shopů se změna netýká, doprava bez přiřazeného typu je tam dál chyba.

= 1.10.0 =
* Velkoobchod (Bombora B2B Agent): objednávky lihovin pro S & V STOCK se do WMS VonTom nikdy neposílají, ani ručně. Objednávka s neoddělenými lihovinami počká na rozdělení, zbytek se pak odešle sám. Na čekající objednávku přijde jeden e-mail.
* Ostatních e-shopů se změna netýká.

= 1.9.5 =
* Messenger: zabalená objednávka s kódem rpd (dopravce má data) se přepne na „Na cestě“. WMS u Messengeru drží rpd až do dne doručení. U ostatních dopravců rpd stav dál nemění.

= 1.9.4 =
* Vracená zásilka (rej, pb, ret, rpa) přepne objednávku sama na „Vráceno na sklad“, zákazník dostane e-mail a provozovatel informaci. Nic není potřeba nastavovat ručně.
* Výjimka DPD: kód pb hlásí WMS i u balíku, který čeká na výdejním místě. Stav se proto nemění, dokud nepřijde další kód; když pb vydrží 10 dní, zásilka se považuje za vrácenou.

= 1.9.3 =
* Zásilka připravená k vyzvednutí (kód WMS rfp) přepne objednávku na „K vyzvednutí“ a zákazník dostane e-mail „Připraveno k vyzvednutí“ se sledovacím číslem. Dřív zůstala na „Na cestě“. Na webu bez tohoto stavu zůstává „Na cestě“.

= 1.9.2 =
* Oprava: nedoručená zásilka (PPL, DPD), která čeká na výdejním místě, už objednávku nepřepne na „Vráceno na sklad“ a zákazník nedostane chybný e-mail. Kódy WMS rej, pb a ret stav nemění; přijde upozornění na e-mail z nastavení, poznámka v objednávce a vlaječka ve sloupci WMS.
* „Vráceno na sklad“ se nastaví automaticky jen při kódu rpa (balík dorazil zpět do skladu).
* Objednávka vrácená ručně do „Na cestě“ se dál sleduje a po vyzvednutí se přepne na stav po doručení.

= 1.9.1 =
* Sloupec WMS: u znovu odeslané objednávky je vedle ikony číslo poslední výdejky (-2, -3…).

= 1.9.0 =
* Automatické odeslání proběhne u každé objednávky jen jednou. Oprava: když ruční opětovné odeslání smazané objednávky selhalo, pojistka ji později odeslala sama.
* Nový sloupec WMS v seznamu objednávek (ve WMS / není ve WMS / chyba / čeká).
* Kontrola stavů sleduje i odeslané objednávky ve stavu Čeká na vyřízení (on-hold); jejich stav nemění.
* E-mail o objednávce smazané ve WMS přijde jen jednou, ne každých 6 hodin.
* Poznámka o ručním odeslání ukazuje, kdo objednávku odeslal.

= 1.8.1 =
* Kontrola stavů každých 15 minut už neukládá objednávky, u kterých se ve WMS nic nezměnilo. Dřív do každé zapsala čas kontroly, WooCommerce tak pokaždé odeslal webhook „objednávka aktualizována“ pro všechny otevřené objednávky (65–86 najednou), Eurofaktura je začala odmítat (HTTP 404) a WooCommerce webhook vypnul.
* Čas poslední kontroly („Načteno“ v rámečku Flash WMS) se ukládá mimo objednávku.

= 1.8.0 =
* Jedno číslo objednávky všude: objednávky očíslované v Bombora → Číslování objednávek jdou do WMS přesně pod svým číslem, bez prefixu. Platí i pro opětovné odeslání (-2, -3) a načítání stavů.
* Starší objednávky (číslo = ID) mají ve WMS dál prefix. Už odeslané objednávky se sledují pod číslem, pod kterým odešly.

= 1.7.0 =
* Objednávka se do WMS odešle hned po přechodu do „Zpracovává se“, bez čekání na frontu WooCommerce. Fronta zůstává jako druhý pokus.
* Pojistka proti neodeslání: každých 5 minut (WP-Cron) nebo při návštěvě webu, když cron neběží, plugin najde objednávky „Zpracovává se“, které ve WMS nejsou, a odešle je. Nezávisí na frontě. Platí pro objednávky z posledních 14 dnů.
* Zaseknutá úloha jiného pluginu už frontu nezablokuje: po 10 minutách se označí jako neúspěšná a fronta pokračuje i bez cronu.
* E-mail, když objednávka není ve skladu déle než 15 minut nebo když výdejka odeslané objednávky ve WMS chybí. Opakuje se po 6 hodinách, dokud se problém nevyřeší.
* Číslo výdejky se ukládá k objednávce při odeslání. Změna předpony v nastavení tak už nerozbije načítání stavů; u dříve odeslaných objednávek (např. CZ80912) si plugin číslo dohledá v poznámkách.
* Přehled: seznam objednávek s chybou a důvodem, objednávky čekající přes 15 minut, varování při zpožděné frontě.
* „Zkontrolovat teď“ proběhne ihned, ne přes frontu. Kontrola stavů hlídá čas po menších dávkách a po přerušení neblokuje další běhy 15 minut, ale jen 4.

= 1.6.3 =
* Poznámka zákazníka se do WMS už neposílá (je pro e-shop, ne pro sklad). Objednávky s dlouhou poznámkou tak Stocki neodmítne.
* Výsledky operací (odeslání objednávek a produktů) jsou barevné: zeleně v pořádku, žlutě nic se nezměnilo / ke kontrole (např. „už ve WMS je“), červeně chyba. Celé upozornění má barvu nejhoršího řádku a souhrn počtů.
* Nové nastavení Pokročilé → Nové produkty ve WMS → Typ vyskladnění (FIFO / FEFO / LIFO / DEFAULT). Posílá se při založení položky jako „rule“. Když ho WMS odmítne nebo ignoruje, produkt se založí bez něj a výsledek je žlutý.
* Kontrola aktualizací se ptá GitHubu jen na větev main (dřív i na releases a tagy). Na serveru s více weby se tak výrazně méně často narazí na limit GitHubu (HTTP 403).

= 1.6.2 =
* Nové tlačítko v boxu Flash WMS u objednávky: „Odeslat znovu jako …-2“. Pošle objednávku do WMS pod dalším volným číslem (-2 až -9) s aktuálními položkami a rozdělením balení, uloží nové číslo pro synchronizaci stavů a zapíše poznámku. Pro případ, kdy je výdejka ve WMS smazaná, ale API ji pod původním číslem vrací dál.
* Ruční a hromadné odeslání kontroluje sledované číslo výdejky (např. -2), ne jen původní číslo objednávky. Hláška „už ve WMS je“ ukazuje číslo výdejky a radí další krok.

= 1.6.1 =
* Flash WMS má vlastní stránku a položku v levém menu přímo nad WooCommerce (dřív záložka ve WooCommerce > Nastavení, kvůli které svítilo menu WooCommerce). Staré odkazy se přesměrují, uložená nastavení zůstávají.
* Nová ikona pluginu (krabice s bleskem) v menu, v hlavičce i v rámečku u objednávky.

= 1.6.0 =
* Nové rozhraní: záložka „Flash WMS“ s hlavičkou (prostředí, verze) a navigací – Přehled, Připojení, Odesílání objednávek, Stavy objednávek, Sklad, Dopravy, Pokročilé, Aktualizace.
* Přehled: stav odesílání (fronta, neodeslané objednávky s odkazy), stavů objednávek (poslední a další kontrola), připojení, skladu a verze; u každé karty hlavní akce.
* Tlačítko „Otestovat připojení“ (ověří API Token a Secret dotazem do WMS).
* Nastavení rozdělené podle účelu, kratší a srozumitelnější popisy, příklady a kódy WMS ve sbalovacích nápovědách; zastaralé volby endpointu přesunuty do Pokročilé.
* Rámeček Flash WMS u objednávky: štítek stavu odeslání, český popis stavu skladu a dopravy, tlačítko „Odeslat do WMS“ u neodeslané objednávky, číslo výdejky sbalené.
* Vlastní jednoduchý styl (admin/css/flash-services-admin.css) načítaný jen na stránkách pluginu a u objednávek.

= 1.5.1 =
* Nová volba „Při nedostatku balení posílat po kusech“: balíčky ze seznamu se posílají jako celá balení, jen pokud jsou ve WMS skladem; chybějící balení se pošlou po kusech, a když nejsou ani kusy, jako balení. Popis a příklady přímo v nastavení, rozdělení v poznámce objednávky.
* Stav skladu z WMS se načítá společně pro tabulku Sklad WMS vs. web i pro odesílání objednávek.
* Stejné SKU z více řádků objednávky se do WMS posílá jako jeden řádek se sečteným množstvím.

= 1.5.0 =
* Odeslání objednávky do WMS běží na pozadí (Action Scheduler) – zákazník nečeká na WMS po návratu z platební brány.
* Při výpadku nebo restartu WMS se odeslání zopakuje (2, 10, 30, 60, 180 min); každý pokus v poznámce objednávky, po posledním neúspěchu poznámka a e-mail. Nové nastavení „E-mail pro upozornění“.
* Duplicitní výdejka (HTTP 409) nebo vypršení času, kdy výdejka ve WMS vznikla, se pozná – objednávka se nepošle dvakrát.
* Chybové hlášky WMS (`msg`) se zobrazují v administraci, poznámkách i v logu.
* Rámeček Flash WMS ukazuje, zda je objednávka odeslaná, a poslední chybu odeslání.
* Objednávky: standardní hromadná akce „Odeslat do WMS“ (místo tlačítka nad tabulkou); u odeslaných objednávek se nejdřív ověří, zda výdejka ve WMS je.
* Produkty: hromadná akce „Odeslat do WMS“ s výsledkem pro každý produkt; EAN z pole WooCommerce „GTIN, UPC, EAN nebo ISBN“ přes `item/add-ean/`; posílají se jen zdokumentovaná pole (kód, název) – dříve se posílalo ID produktu jako značka, text „virtuální balíček“ jako EAN a prázdná váha; existující položka (409) už není chyba; variabilní produkty se posílají jako varianty.
* Všechny texty pluginu v češtině, textová doména `flash-services`, Tested up to 7.2.
* Odstraněn nepoužívaný soubor `class-flash-serices-order.php`.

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
* Pravidla (jen dopředu): WMS „Hotovo“ (`ok`) → Zabaleno; převzetí dopravcem (`arr`, `pfd`, `dep`, `att`, `cus`) → Na cestě; na výdejním místě (`rfp`) → K vyzvednutí; doručeno (`del`) → stav z nastavení (výchozí Dokončeno); vrací se nebo vráceno (`rej`, `pb`, `ret`, `rpa`) → stav z nastavení (výchozí Vráceno na sklad); `pb` u DPD až po 10 dnech. `rpd` (dopravce má jen data) a `can` stav nemění; jen u Messengeru `rpd` → Na cestě.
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
