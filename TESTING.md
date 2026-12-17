# Flash Services API - manualny testovaci checklist

Tento checklist je urceny na rychle overenie po upravach pluginu. Najlepsie je testovat na staging webe s Dev modom.

## Zakladna priprava

- [ ] WooCommerce je aktivny.
- [ ] Plugin Flash Services API je aktivny.
- [ ] V nastaveniach je vyplneny API Token a API Secret.
- [ ] Dev mod je nastaveny podla prostredia.
- [ ] V `WooCommerce > Nastavenia > Flash Shipping` prebehla synchronizacia doprav.
- [ ] Kazda testovana WooCommerce doprava ma vybrany WMS dopravny typ.

## Odoslanie beznej objednavky

- [ ] Vytvor objednavku s jednoduchym produktom.
- [ ] Nastav objednavke stav `processing`.
- [ ] Over, ze sa objednavka odoslala do WMS.
- [ ] Over, ze objednavka dostala meta `order_wms_success`.
- [ ] Pri rucnom znovuodoslani z administracie sa meta zmaze a objednavka sa odosle znova.

## PPL Parcelshop / vydajne miesto

- [ ] Vytvor objednavku s PPL Parcelshop dopravou.
- [ ] Over, kde PPL plugin uklada parcelshop ID.
- [ ] Ak treba, dopln meta kluc do pola pri danej doprave v nastaveniach.
- [ ] Odošli objednavku do WMS.
- [ ] Over, ze payload obsahuje `shipping_extern_id`.
- [ ] Over, ze hodnota vo WMS zodpoveda zvolenemu Parcelshop ID.

## Packeta / Zasilkovna

- [ ] Vytvor objednavku s vydajnym miestom Packeta/Zasilkovna.
- [ ] Odošli objednavku do WMS.
- [ ] Over, ze sa `shipping_extern_id` nacital z meta dat alebo z tabulky `packetery_order`.

## Bundle produkty

- [ ] V nastaveniach nechaj testovany bundle mimo zoznamu.
- [ ] Vytvor objednavku s bundle produktom.
- [ ] Over, ze sa do WMS odoslali iba polozky bundle produktu.
- [ ] Pridaj bundle produkt do nastavenia `Bundle produkty posielat ako hlavny produkt`.
- [ ] Vytvor novu objednavku s tymto bundle produktom.
- [ ] Over, ze sa do WMS odoslal iba bundle produkt a nie jeho polozky.

## WPML preklady

- [ ] Vyber CZ/default bundle produkt v nastaveni.
- [ ] Vytvor objednavku s EN alebo RU prekladom toho isteho bundle produktu.
- [ ] Over, ze sa pouzilo SKU default/CZ produktu.
- [ ] Over, ze sa spravanie bundle exportu aplikovalo aj na preklad.

## Produkty

- [ ] Vyber jeden alebo viac produktov v zozname produktov.
- [ ] Klikni `Send WMS`.
- [ ] Over uspech alebo chybovu hlasku v administracii.
- [ ] Over, ze sa do WMS posiela iba produkt z default jazyka.

## REST sync endpoint

- [ ] Zavolaj `/wp-json/flash-sync/v1/orders/?limit=2&page=1` ako admin s pravom `manage_woocommerce`.
- [ ] Zavolaj endpoint externe cez hlavicky `X-ApiToken` a `X-ApiSecret`.
- [ ] Over, ze neplatne prihlasenie vrati HTTP 401.
- [ ] Over, ze pri vacsom pocte objednavok odpoved vrati `next_url`.
- [ ] Over, ze sa aktualizuje stav objednavky a meta `wms_packages`, ak API vrati shipment number.

## Logging

- [ ] Vyvolaj chybu API, napriklad zly token na stagingu.
- [ ] Skontroluj `WooCommerce > Status > Logs`.
- [ ] Over, ze log ma zdroj `flash-services`.
- [ ] Over, ze log neobsahuje API token ani API secret.
