# Flash Services API – ruční testovací checklist

Ověření po úpravách pluginu. Nejlépe na stagingu se zapnutým Dev režimem (demo API Stockisimo).

## Příprava

- [ ] WooCommerce je aktivní, plugin Flash Services API je aktivní.
- [ ] V `Flash WMS > Nastavení` je vyplněný API Token a API Secret, Dev režim odpovídá prostředí.
- [ ] V sekci Dopravy proběhla synchronizace doprav a každá testovaná doprava má vybraný typ dopravy WMS.

## Odeslání objednávky

- [ ] Nová objednávka s jednoduchým produktem → stav Zpracovává se.
- [ ] Objednávka je ve WMS hned po odeslání stránky; akce `flash_services_send_order` (o 2 minuty později) už nic neodešle.
- [ ] Pojistka: zablokovaná fronta a neodeslaná objednávka starší než 4 minuty → `wp cron event run flash_services_guard` ji odešle.
- [ ] V poznámkách objednávky je „WMS: objednávka odeslána (výdejka …)“, rámeček Flash WMS ukazuje „Odesláno do WMS: ano“.
- [ ] Výpadek WMS (např. špatná adresa API / vypnutý demo server): poznámka „odeslání se nezdařilo (pokus 1/6) … Další pokus v …“ a naplánovaný další pokus.
- [ ] Chyba v datech (doprava bez mapování): poznámka „objednávka NEBYLA odeslána“, e-mail na adresu z nastavení, žádné další pokusy.
- [ ] Objednávky → označit → Hromadné akce → Odeslat do WMS: nad seznamem výsledek pro každou objednávku; u už odeslané „už ve WMS je“.

- [ ] Smazat odeslanou objednávku ve WMS → po kontrole stavů oranžový křížek ve sloupci WMS; ani po `wp cron event run flash_services_guard`, ani po přepnutí on-hold → Zpracovává se se sama neodešle.
- [ ] „Odeslat do WMS“ u smazané objednávky → odešle se, zelená fajfka, v poznámce jméno uživatele.

- [ ] „Odeslat znovu jako …-2“ → ve sloupci WMS je vedle ikony „-2“.

## Výdejní místo (PPL Parcelshop, Packeta)

- [ ] Objednávka s výdejním místem → odeslaná data obsahují `shipping_extern_id` se správným ID (kontrola přes „Test dat objednávky“ v nastavení API).

## Balíčky

- [ ] Balíček mimo seznam „Balíčky posílat jako jeden produkt“ → do WMS jdou jen jeho položky.
- [ ] Balíček v seznamu → do WMS jde jen balíček; funguje i pro překlad (EN/RU) – použije se SKU hlavního jazyka.

## Produkty

- [ ] Produkty → označit produkt s vyplněným EAN → Hromadné akce → Odeslat do WMS → „založeno ve WMS“ + „EAN … přidán“.
- [ ] Opakované odeslání stejného produktu → „ve WMS už existuje“ (ne chyba).
- [ ] Produkt bez SKU → srozumitelná chyba; variabilní produkt → výsledek pro každou variantu.

## Synchronizace stavů

- [ ] Objednávka u detailu → „Synchronizovat z WMS“ → stav a čas synchronizace v rámečku Flash WMS.
- [ ] `Flash WMS > Nastavení` → „Synchronizovat všechny teď“ → „Poslední běh“ se aktualizuje.

- [ ] Druhá synchronizace beze změny ve WMS: „Naposledy upraveno“ u objednávky se nezmění a v logu `webhooks-delivery` nepřibude `order.updated`.

- [ ] PPL / DHL: `rej`, `pb`, `ret`, `rpa` → Vráceno na sklad, e-mail zákazníkovi i provozovateli jednou. DPD: `pb` → beze změny a bez e-mailu, `del` → stav po doručení, `pb` déle než 10 dní → Vráceno na sklad.

- [ ] WMS vrátí `rfp` → K vyzvednutí, jeden e-mail zákazníkovi se sledovacím číslem; další kontrola nic neposílá; potom `del` → stav po doručení.

- [ ] Messenger: `ok` + `rpd` → nejdřív Zabaleno, při další kontrole Na cestě, `del` → stav po doručení. PPL / DPD s `rpd` zůstane Zabaleno.

- [ ] Velkoobchod: objednávka s vínem a lihovinami → čeká; po oddělení lihovin se odešle jen víno; objednávka S & V STOCK se neodešle ani tlačítkem.

- [ ] Velkoobchod: objednávka s obecnou „Doprava“ bez typu z WMS → čeká, jeden e-mail; po výběru dopravce a kliknutí na „Odeslat do WMS“ je ve WMS s tímto dopravcem. Hromadné odeslání bez výběru ji neodešle. Na maloobchodu zůstává doprava bez typu chybou.

## Logy

- [ ] Chyba API je v `WooCommerce > Stav > Protokoly`, zdroj `flash-services`, včetně HTTP kódu a hlášky WMS; nejsou tam tokeny.
