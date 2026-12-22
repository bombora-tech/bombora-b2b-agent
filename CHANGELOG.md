# Changelog

## [1.38.0] - 2026-12-22

### Přidáno
- Messenger: u dobírky se posílá `variabilni_symbol` (pod ním Messenger pošle vybranou dobírku). Zdroj v nastavení „Messenger – variabilní symbol“: číslo objednávky (výchozí), číslo faktury S&V pro zákazníka, nebo faktury Bombora → S&V; jen číslice, max. 10, bez faktury číslo objednávky. Před objednáním jde VS v objednávce ručně upravit; objednaná zásilka ukazuje použitý VS a poznámka ho uvádí.
- S&V STOCK / Messenger: výsledek akce (objednání Messengeru, zadat přepravu znovu, e-mail skladu, hledání faktury, nahrání faktury, štítky, rozdělení…) se po přesměrování ukáže nahoře v objednávce jako výrazné hlášení – zelené ✔ při úspěchu, červené ✖ s důvodem chyby (z poznámek objednávky přidaných během akce).

## [1.37.0] - 2026-12-22

### Změněno
- Jedno číslo objednávky všude: objednávky očíslované v Bombora → Číslování objednávek mají v Eurofaktuře (reference proformy, objednávky přijaté i dokladů S&V STOCK) a u Messengeru stejné číslo jako v e-shopu, bez „VO-“ a „-SV“. Starší objednávky (číslo = ID) zůstávají beze změny.
- Faktury k dříve vystaveným proformám se dál párují i podle původní reference „VO-…“.

## [1.36.0] - 2026-12-03

### Přidáno
- **Na webu jen zboží skladem** (záložka Sklad, výchozí zapnuto): výpisy, kategorie, vyhledávání, smyčky Bricks a související produkty zobrazují jen produkty se stavem „Skladem“; předobjednávky („Na objednávku“) a vyprodané zboží se skryjí a nejdou vložit do košíku. Platí pro celý sortiment, nejen pro zboží z Eurofaktury.
- Jednorázově po aktualizaci + tlačítko „Zrušit všechny předobjednávky“: všem produktům a variantám vypne „objednávky do vyprodání“, produkty bez správy skladu se stavem „Na objednávku“ přepne na „Není skladem“.

## [1.35.0] - 2026-12-03

### Změněno
- Sklad z Eurofaktury: objednávka nad stav (předobjednávka / „na cestě“) je vypnutá i u zboží z Flash Services – na webu se zobrazuje a lze objednat jen zboží skladem, jako dříve. Po aktualizaci se nastavení jednorázově přepne a hned proběhne synchronizace, která produktům vrátí „Nepovolit objednávky do vyprodání“ (zboží s 0 ks = Není skladem). Volbu lze v nastavení znovu zapnout.
- Zobrazení „Skladem N ks“ u zboží z Flash Services zůstává.

## [1.34.0] - 2026-12-03

### Přidáno
- Sklad z Eurofaktury: u zboží z Flash Services se zobrazuje skutečné množství skladem („Skladem 30 ks“ / „In stock: 30 pcs“, text v nastavení, `%d` = počet). Při 0 ks „Na cestě“.
- Zboží z Flash Services s povolenou objednávkou nad stav je vždy objednatelné (`woocommerce_product_is_in_stock`, priorita 999) – přebije i pravidlo „méně než celý karton = není skladem“. Lihoviny se nemění.

## [1.33.0] - 2026-12-03

### Přidáno
- Sklad z Eurofaktury – **objednávka nad stav skladu (zboží na cestě)**: synchronizace nastaví u ostatního zboží (Flash Services) „Povolit objednávky do vyprodání“ = Povolit, ale upozornit; u lihovin (DS Kladno) zakázat. Obojí lze přepnout v nastavení.
- Zákazník vidí upozornění (text CZ/EN v nastavení): dostupnost „Na cestě“ při 0 ks, hláška po přidání do košíku („X ks na cestě…“), u položky v košíku „Skladem N ks, M ks na cestě“, souhrn v košíku a pokladně; v objednávce a e-mailu položka „Na cestě (ks)“.
- Náhled: sloupec „Nad stav“ a poznámka „povolit / zakázat objednávku nad stav“.

## [1.32.0] - 2026-12-03

### Změněno
- Sklad z Eurofaktury: výběr skladů zaškrtávátky ze seznamu skladů, které vrací Eurofaktura (+ ruční doplnění kódu). Zvlášť „Sklady lihovin“ a „Sklady ostatního zboží“; více vybraných skladů se sčítá. Nezaškrtnuté sklady (např. VINISTO) se úplně ignorují. Sklad může být jen v jedné skupině (lihoviny mají přednost).
- Dříve uložené kódy (text) se převezmou automaticky.
- Náhled: u každého skladu Eurofaktury je uvedeno, zda se použije (lihoviny / ostatní) nebo ignoruje; sloupec „Jiné sklady“ odstraněn.

## [1.31.1] - 2026-12-03

### Opraveno
- Sklad z Eurofaktury: odpověď `WarehouseGetArticleStockQuantity` se čte tolerantně – záznamy `StockQuantityInfo` kdekoli v odpovědi, i jako jediný objekt nebo s XML atributy (`@productCode`, `@attributes`). Dřív mohla skončit chybou „Eurofaktura nevrátila žádné skladové artikly“.
- Prázdný souhrnný seznam artiklů už synchronizaci nezastaví – použijí se artikly ze stavu po skladech (varování v logu).
- Když odpověď neobsahuje žádné artikly, uloží se zkrácená surová odpověď do logu `zg-b2b-sklad` a zobrazí se pod chybou v Náhledu.

## [1.31.0] - 2026-12-03

### Přidáno
- Modul **Sklad z Eurofaktury (dva sklady)** – nová záložka „Sklad“. Stav se načítá přes Eurofaktura API (`WarehouseGetArticleStockQuantity`) po skladech a každý produkt dostane množství jen ze svého skladu: kategorie lihovin (výchozí = kategorie z modulu S&V) ze skladu lihovin (DS Kladno), vše ostatní z hlavního skladu (Flash Services). Zásoba lihovin ve Flash Services se ignoruje.
- Párování SKU = kód artiklu; produkty, které Eurofaktura nezná (sady, balíčky), se nemění. Záporný stav = 0.
- Volba množství: Dostupné (skladem − rezervace, výchozí) / Skladem. Interval 5–60 min (Action Scheduler).
- Produktům nalezeným v Eurofaktuře se zapne správa skladu (brandy a čača s ručním „Skladem“) – lze vypnout.
- U produktu / varianty: Zásoby → „Sklad v Eurofaktuře“ (automaticky / sklad lihovin / hlavní sklad / nesynchronizovat).
- Nástroje: „Náhled (nic nezapíše)“ s tabulkou stavů po skladech a kódy skladů z Eurofaktury, „Synchronizovat nyní“, log `zg-b2b-sklad`.
- Pojistky: při chybě API, prázdné odpovědi nebo kódu skladu, který Eurofaktura nevrátila, se nic nezapisuje (sortiment se nikdy omylem nevynuluje). Nouzové vypnutí `ZG_B2B_STK_DISABLE`.

## [1.30.0] - 2026-12-02

### Přidáno
- Detail objednávky (všechny objednávky): výběr „Způsob platby“ ve sloupci Obecné. Synchronizuje se do nativního pole WooCommerce (Fakturace → Způsob platby) a ukládá se tlačítkem „Aktualizovat“. Mění se jen e-shop (Eurofaktura ani Messenger ne); změna se zapíše do poznámky objednávky.
- Je-li u objednávky lihovin už objednaný Messenger, karta upozorní a při změně dobírka ↔ bez dobírky se zapíše poznámka, že je potřeba „Zadat přepravu znovu“.

## [1.29.0] - 2026-12-01

### Přidáno
- Messenger: tlačítko „Zadat přepravu znovu“ u objednané zásilky – zásilku přesune do historie (`_zg_sv_msg_old`) a umožní objednat Messenger znovu (např. po smazání zásilky v rozhraní Messengeru). Zásilku u Messengeru neruší.
- Messenger: před objednáním lze ručně upravit počet balíků (štítků) a váhu každého balíku (předvyplněno podle kartonů / „Hmotnost 1 balíku“). Ruční úprava se poznamená do poznámky objednávky.
- U objednané zásilky se ukazuje počet a váhy balíků; e-mail skladu uvádí skutečně objednaný počet balíků.

### Změněno
- Messenger `hmotnost` se posílá s přesností na 0,1 kg (součet vah balíků).

## [1.28.0] - 2026-12-01

### Přidáno
- S&V STOCK: karta „Odeslat skladu“ v objednávce lihovin – tlačítkem odešle e-mail na e-mail skladu (+ Cc) s fakturou Bombora → S&V a štítky Messenger v PDF v příloze. Karta ukazuje, zda je faktura nalezená a štítky připravené, a kdy/kam byl e-mail odeslán.
- Faktura Bombora → S&V se dohledá v Eurofaktuře automaticky (odběratel S&V od data objednávky; shoda čísla objednávky, jinak jediná faktura se stejnou částkou), tlačítkem „Najít v Eurofaktuře“, nebo ručně zadaným číslem.
- Párování faktury bere jen vystavené faktury (ne koncepty) a částku dokladu (`documentAmount`); faktura vystavená v Eurofaktuře z objednávky přijaté se najde podle čísla objednávky (`salesOrderRef`).
- Nastavení: „E-mail skladu – kopie (Cc)“ (více adres oddělených čárkou; prázdné = kontaktní e-mail obchodu).

### Změněno
- E-mail skladu se už neodesílá automaticky po objednání Messengeru (štítky ani faktura v tu chvíli nemusí být hotové) – jen tlačítkem; bez faktury nebo štítků se neodešle a důvod se zapíše do poznámky. Tlačítko „Poslat S&V znovu“ nahradilo „Odeslat skladu znovu“.

## [1.27.0] - 2026-12-01

### Přidáno
- Messenger: počet balíků (= štítků) podle kartonů – každý celý karton položky je 1 balík, neúplný karton další balík. Velikost kartonu = krok množství produktu z Min Max Quantities (`_wcmmq_step`, u varianty i z rodiče; filtr `zg_b2b_sv_carton_size`). Produkty bez velikosti kartonu se dál počítají podle hmotnosti / „Max. kg na balík“. Přepínač v nastavení S&V STOCK (výchozí zapnuto).
- Detail objednávky: u tlačítka „Objednat Messenger“ se ukazuje počet balíků (štítků).

### Změněno
- Messenger: hmotnost se posílá pevně za balík – nové nastavení „Hmotnost 1 balíku (kg)“, výchozí 10 kg (1 karton = 1 balík = 10 kg); `hmotnost` zásilky = počet balíků × tato hodnota. Prázdné = skutečná hmotnost z produktů.

## [1.26.3] - 2026-11-30

### Přidáno
- S&V STOCK: panel lihovin se v detailu objednávky zobrazuje vodorovně nahoře nad objednávkou (karty Objednávka, Eurofaktura, Messenger, Faktura S&V, Platba zákazníka) místo boxu v postranním sloupci; u objednávek bez lihovin se nezobrazuje. Tlačítko „Štítky PDF“ je zvýrazněné a otevírá se v nové záložce.

### Opraveno
- Messenger: `dobirka` se posílá jako přepínač 0/1, částka v novém poli `dobirka_castka` (dříve Messenger zásilku odmítl).
- Messenger: každá chyba objednání (chybějící údaje, chyba spojení, odmítnutí API) se zapíše do poznámky objednávky; dříve se část chyb nezobrazila vůbec.
- Messenger: text chyby z API se čte z pole `message` (dříve jen `zprava`, takže se zobrazovalo jen „zásilka nebyla přijata“); chyby dat se vypisují s diakritikou.
- Messenger: chyba spojení s API se zapisuje do logu `zg-b2b-eurofaktura`.

## [1.26.2] - 2026-11-30

### Opraveno
- Doprava zdarma: po běžném uložení se už nezobrazuje mylné upozornění „formulář byl otevřený ze staršího stavu“ (WordPress volá sanitize 2×).

## [1.26.1] - 2026-11-30

### Opraveno
- Doprava zdarma: nastavení už nepřepíše uložení z dříve otevřené (zastaralé) záložky nastavení B2B Agenta – modul si hlídá číslo revize. Zastaralé uložení ponechá aktuální hodnoty dopravy (ostatní záložky se uloží normálně) a zobrazí upozornění.

## [1.26.0] - 2026-11-30

### Přidáno
- Doprava zdarma: nová volba ceny dopravy **„Pevná cena podle hmotnosti“** (pásma „do X kg / nad X kg“, cena v Kč i €). Cena v € je přesně zadaná částka – bez přepočtu kurzem WCML (dříve např. 750 Kč → 30,38 € místo 30 €). Pásmo „nad 100 kg“ platí od 100,01 kg (stejně jako „do 100 kg“ ve WPify).

## [1.25.9] - 2026-11-30

### Změněno
- S&V STOCK: přehlednější poznámka v dokladech Eurofaktury pro S&V – bloky „Konečný zákazník“ (firma, IČO/DIČ, sídlo, doručení), „Kontakt“ (každý údaj na samostatném řádku) a pod čarou číslo objednávky e-shopu a platba.

## [1.25.8] - 2026-11-30

### Opraveno
- S&V STOCK: napojení e-shopu v Eurofaktuře si stahovalo objednávku lihovin přes WooCommerce REST API a zakládalo ji jako objednávku zákazníka (odběratel zákazník, sklad FLASH SERVICES, bez poznámky). Požadavkům REST API s klíčem Eurofaktury (popis klíče obsahuje „eurofaktura“, filtr `zg_b2b_ef_rest_key_match`) se teď objednávky lihovin nezobrazují (seznam je vynechá, detail vrátí 404).
- Původní objednávku už B2B Agent při rozdělení do Eurofaktury nezakládá – přenáší ji napojení e-shopu se stejným číslem (dříve vznikala dvakrát).
- Před založením objednávky přijaté se ověří, zda už v Eurofaktuře není se stejným číslem: u původní objednávky se jen převezme, u objednávky lihovin s jiným odběratelem než S&V se nic nezaloží a poznámka řekne, co smazat.

## [1.25.7] - 2026-11-30

### Opraveno
- S&V STOCK: objednávka lihovin dostane při rozdělení **vlastní číslo z modulu Číslování objednávek** (Bombora Manager). Dříve převzala číslo původní objednávky (obě měly např. GG2690001). Dříve rozdělené objednávky se jednorázově přečíslují (poznámka v objednávce).

### Změněno
- Objednávky přijaté v Eurofaktuře (lihoviny i původní objednávka) se zakládají **se stejným číslem jako ve WooCommerce** (SalesOrderImport). Nepřijme-li Eurofaktura číslo, založí se s číslem z její řady a do poznámky se zapíše důvod.
- Číslo objednávky u objednávky lihovin v Eurofaktuře: „VO-<původní objednávka>-SV“.

### Přidáno
- Tlačítko „Přečíslovat na …“ v boxu S&V STOCK, má-li objednávka v Eurofaktuře jiné číslo než v e-shopu: založí novou se stejným číslem a starou smaže (s potvrzením).

## [1.25.6] - 2026-11-30

### Přidáno
- S&V STOCK: při rozdělení se v Eurofaktuře založí jako **objednávka přijatá** i původní objednávka (odběratel = zákazník, číslo „VO-…“, bez lihovin, s dopravou) – bez faktury, fakturuje se ručně v Eurofaktuře. Existuje-li už, aktualizují se její položky (SalesOrderUpdate). Při „Vrátit do původní objednávky“ se položky v Eurofaktuře vrátí.
- V boxu S&V STOCK u původní objednávky: „Objednávka v Eurofaktuře“ – číslo, „Založit v Eurofaktuře“ / „Aktualizovat položky“.

## [1.25.5] - 2026-11-30

### Změněno
- S&V STOCK: tlačítko „Vystavit v Eurofaktuře“ (faktura Bombora → S&V přes API) je skryté – faktury se zatím vystavují ručně v Eurofaktuře z objednávky přijaté. Zapnout lze v nastavení modulu S&V STOCK („Zobrazit tlačítko Vystavit fakturu Bombora → S&V“). Již vystavené faktury se v boxu dál zobrazují.

## [1.25.4] - 2026-11-30

### Přidáno
- S&V STOCK: po rozdělení se objednávka lihovin automaticky založí v Eurofaktuře jako **objednávka přijatá** (SalesOrder) s odběratelem S&V STOCK, skladem S&V a konečným zákazníkem v poznámce. U dříve rozdělených objednávek tlačítko „Založit v Eurofaktuře“ v boxu S&V STOCK. Zákazník ji nevidí; plugin Eurofaktura.cz objednávku lihovin dál nedostává (žádná faktura zákazníkovi).

### Opraveno
- Faktura Bombora → S&V: chyba Eurofaktury „Document cannot be issued retroactively…“ (v číselné řadě je doklad s pozdějším datem) – doklad se automaticky vystaví s nejbližším povoleným datem, splatnost se posune o stejný počet dní; do poznámky objednávky se zapíše.
- Objednávka lihovin s položkou bez DPH (zdanitelný produkt): DPH se při rozdělení / přepočtu / vystavení dokladu dopočítá podle sazby produktu (respektuje osvobození od DPH). Dříve by faktura pro S&V vyšla s 0 % DPH.

## [1.25.3] - 2026-11-30

### Opraveno
- S&V STOCK – rozdělení objednávky: po přesunu lihovin se obě objednávky přepočítají včetně DPH. Dříve `calculate_totals( false )` nepřepočítalo DPH objednávky, takže původní objednávka měla v celkové částce i DPH za lihoviny a objednávka lihovin byla bez DPH. Totéž při „Vrátit do původní objednávky“.
- Jednorázově se při první návštěvě administrace přepočítají už dříve rozdělené objednávky (do poznámky objednávky se zapíše stará → nová částka, původní objednávka se znovu synchronizuje s Eurofakturou).

### Přidáno
- Tlačítko „Přepočítat částky obou objednávek“ v boxu S&V STOCK u původní objednávky i u objednávky lihovin.

## [1.25.2] - 2026-11-30

### Změněno
- Doprava zdarma – nové, srozumitelnější nastavení: každá zóna jako karta s poli „Doprava zdarma od (Kč / €)“, „Název na webu (CZ / EN)“ a volbou ceny dopravy pod hranicí – **podle nastavení ve WooCommerce** (např. hmotnost ve Flexible Shipping) nebo **pevná cena podle hodnoty objednávky** v přehledné tabulce „Objednávka od → Cena dopravy“ s tlačítkem „+ Přidat další cenu“ (místo textového pole se svislítky).
- Pod každou zónou živý náhled „Jak to uvidí zákazník“ (např. Objednávka 0 – 14 999 Kč → doprava 3 500 Kč / 140 €, od 25 000 Kč → zdarma).
- Kód zóny pro shortcode přesunut do rozbalovací části „Pro shortcode a tabulku na webu“.

## [1.25.1] - 2026-11-30

### Přidáno
- Doprava zdarma: funkce pro šablony webu `zg_b2b_fs_info()` (zóna, hranice, zbývá, % pro aktuální košík) a `zg_b2b_fs_threshold_for( 'CZ', '11000' )` (hranice pro zemi + PSČ v aktuální měně). Ukazatele a texty v designu VO (košík, lišta košíku, úvodní stránka) z nich berou částky místo pevných Kč přepočítaných kurzem WCML.

### Změněno
- Vlastní řádek „Do dopravy zdarma zbývá“ se nezobrazí, pokud má web vlastní ukazatel z designu VO (nezdvojuje se).

## [1.25.0] - 2026-11-30

### Přidáno
- **Modul Doprava zdarma (CZK / EUR)** – nová záložka Bombora → B2B Agent → Doprava zdarma. Jedna tabulka hranic dopravy zdarma pro všechny zóny WooCommerce, pevně v Kč i v € (EUR se nepřepočítává kurzem; prázdné € = Kč / nastavený kurz).
- Porovnává se **hodnota zboží bez DPH po slevách** (celý košík vč. lihovin a piva) – nezávisle na tom, zda web zobrazuje ceny s DPH.
- Po dosažení hranice dostanou všechny placené metody zóny (Flexible Shipping, paušál…) cenu 0 a popisek „zdarma“; nativní „Doprava zdarma“ se zobrazí podle hranice z modulu. Osobní odběr se nemění.
- Volitelně **ceny dopravy podle hodnoty objednávky** pro zónu, pevně v Kč i € (např. NL: do 15 000 Kč / 600 € → 3 500 Kč / 140 €, dále 3 000 Kč / 120 €).
- Košík a pokladna: řádek „Do dopravy zdarma zbývá … bez DPH“ s ukazatelem podle zóny doručovací adresy (CZ+EN).
- Shortcody `[zg_free_shipping zone="kód"]` (hranice v aktuální měně) a `[zg_free_shipping_table]` (tabulka zón CZ/EN) – stránka Doprava, VOP, patička; po změně v nastavení se částky změní všude.
- Nouzové vypnutí: `define( 'ZG_B2B_FS_DISABLE', true );` ve `wp-config.php`.

## [1.24.2] - 2026-11-28

### Změněno
- S&V STOCK: splatnost faktur S&V je **jen interní**, výchozí **14 dní** od nahrání. Zákazník v Můj účet u lihovin nevidí „Nezaplaceno“ ani „Po splatnosti“ – jen neutrální „Dle faktury S&V“, dokud ručně neoznačíte „Zaplaceno“; lihoviny se nepočítají do souhrnu „Neuhrazeno“. (O platbě zákazníka se dozvídáte až od S&V – zákazník tak nikdy neuvidí chybný stav.) V adminu dál vidíte splatnost a „Po splatnosti“.

## [1.24.1] - 2026-11-28

### Změněno
- S&V STOCK: splatnost faktury S&V pro zákazníka se počítá **automaticky – datum nahrání + 10 dní** (nastavitelné: „Splatnost faktur S&V pro zákazníka (dny)“). Pole u nahrání je předvyplněné a lze ho přepsat; prázdné = automaticky. Bez zaškrtnutí „Už zaplaceno“ zůstane faktura neuhrazená a po splatnosti se zákazníkovi ukáže „Po splatnosti“.

## [1.24.0] - 2026-11-28

### Přidáno
- S&V STOCK – faktura Bombora → S&V v Eurofaktuře: odběratel se napojí na partnera **S & V STOCK** v adresáři Eurofaktury podle IČO (`buyerDocumentID`, Eurofaktura doplní IČO, DIČ a sídlo). Do poznámky faktury se zapíše **konečný zákazník** (firma, IČO, DIČ, sídlo), **doručení / provozovna**, kontakt, číslo objednávky (i původní) a poznámka zákazníka.
- S&V STOCK – **stav platby zákazníka ručně** (box S&V STOCK → „4. Platba zákazníka“: Nezaplaceno / Zaplaceno + splatnost). Při nahrání faktury S&V se nastaví „Nezaplaceno“ se zadanou splatností (nebo „Zaplaceno“ zaškrtnutím). Zákazník v Můj účet vidí stav lihovin pod stavem hlavní objednávky; po splatnosti automaticky „Po splatnosti“. Stav z Eurofaktury se u objednávek lihovin nikdy nebere (faktura v Eurofaktuře je Bombora → S&V).

### Opraveno
- Faktura Bombora → S&V podle dokumentace API: `documentCurrency`, `paymentDueDate`, `status: IssuedInvoice`, `type: Gross`, `methodOfPayment`, DIČ v `buyerTaxNumber`.

## [1.23.3] - 2026-11-28

### Opraveno
- Eurofaktura API: odpověď „noDocumentsFound“ (výpis bez výsledků) se bere jako prázdný seznam, ne jako chyba (dříve to zbytečně počítalo chyby a psalo do logu).

## [1.23.2] - 2026-11-28

### Změněno
- Nastavení Eurofaktura API: pole pojmenovaná stejně jako v Eurofaktuře – **API username**, **API Password**, **API Web Services token** – s nápovědou, kde hodnotu najít. Mezery na začátku/konci zkopírovaných údajů se ignorují.

## [1.23.1] - 2026-11-28

### Opraveno
- Adresa Eurofaktura API vrácena na `https://eurofaktura.cz/WebServicesCZ/API` (ověřeno – odpovídá JSON API; `/rcz/WebServices/API` z 1.23.0 vrací HTTP 400). Chybná hodnota z 1.23.0 se automaticky nahradí.

## [1.23.0] - 2026-11-27

### Přidáno
- **Stav platby v Můj účet (CZ+EN)**: nový sloupec „Platba“ u objednávek (Zaplaceno / Nezaplaceno · splatnost / Po splatnosti / Částečně uhrazeno · zbývá / Dobírka), nad seznamem souhrn „Neuhrazeno … z toho po splatnosti …“ a v detailu objednávky stav platby a zbývající částka. Stav se bere z Eurofaktury (SalesInvoiceGet / SalesQuoteGet: `documentAmount`, `amountAlreadyPaid`, `amountLeftToBePaid`, `paymentDueDate`), u plateb bránou (Comgate) z WooCommerce. Platby se dál evidují jen v Eurofaktuře.
- Načítání na pozadí každou hodinu (jen neuhrazené doklady, max. 40 volání na běh), po změně stavu objednávky za 5 min; v detailu objednávky v adminu stav platby a tlačítko „Aktualizovat platbu“. Zapíná se v Bombora → B2B Agent → Eurofaktura („Stav platby v Můj účet“).
- Dohledání faktury k proformě přes přímou vazbu v Eurofaktuře (`SalesQuoteGet` → `salesInvoicesRef`); stornované faktury se nepárují.

### Opraveno
- API klient: při 404 / ne-JSON odpovědi zkusí známé varianty adresy a funkční použije. Dodržuje limit Eurofaktury 1 požadavek / s.
- Proforma (SalesQuoteCreate) podle dokumentace API: `documentCurrency` (místo `currency`), `validUntil` (místo neexistujícího `dateDue`, výchozí 10 dní), doručovací adresa jako objekt `Address`, `type: Gross` (B2B ceny bez DPH), `methodOfPayment: BankTransfer`, jazyk dokladu podle jazyka objednávky (EN → English), `buyerVatRegistration` u plátců DPH a `apiTransactionId` (opakovaný pokus nevytvoří druhou proformu).

## [1.22.0] - 2026-11-27

### Přidáno
- S&V STOCK – seznam objednávek ve WooCommerce: objednávka lihovin dostane datum původní objednávky (+1 s), takže je v seznamu hned u ní. Pod číslem původní objednávky odkaz „↳ lihoviny #X · stav“, objednávka lihovin má štítek „Lihoviny S&V · k #Y“ a odsazený, barevně odlišený řádek.
- Jednorázově: už rozdělené objednávky lihovin dostanou datum původní objednávky.

## [1.21.3] - 2026-11-26

### Opraveno
- S&V STOCK – dobírka: Messenger dostane jako dobírku celkovou částku objednávky lihovin (dříve vždy 0). E-mail pro S&V uvádí způsob platby a částku dobírky, box „S&V STOCK – lihoviny“ ukazuje platbu a dobírku. (Název platby a částka se do objednávky lihovin propisovaly už dřív; poplatky, např. za dobírku, zůstávají v původní objednávce.)

## [1.21.2] - 2026-11-26

### Změněno
- S&V STOCK: objednávka lihovin dostane jako dopravu **způsob zvolený v pokladně** (např. „Doručení na adresu“) za 0 Kč – poplatek zůstává v původní objednávce. Při nastavení „Přesunout do objednávky lihovin“ se přesune i s poplatkem.
- Jednorázová úprava: u už rozdělených objednávek se řádek „Messenger – S&V STOCK“ nahradí dopravou z původní objednávky (0 Kč).

## [1.21.1] - 2026-11-26

### Opraveno
- S&V STOCK: objednávka lihovin se mohla dostat do Eurofaktury. Blokují se teď **všechny** webhooky do Eurofaktury (vybraný v pluginu Eurofaktura.cz i další se stejnou adresou / doménou Eurofaktury) a modul Doklady pro objednávky lihovin nikdy nevolá `order.refresh` (mohl objednávku v Eurofaktuře založit).
- S&V STOCK: objednávka lihovin už nedostává řádek dopravy „Messenger – S&V STOCK“ (lihoviny se doručují zdarma). Při nastavení „Přesunout do objednávky lihovin“ se přesune původní řádek dopravy.

## [1.21.0] - 2026-11-26

### Změněno
- S&V STOCK – Můj účet (CZ+EN): oddělená objednávka lihovin už není samostatný řádek v seznamu objednávek. Zobrazuje se u původní objednávky: pod číslem objednávky odkaz „+ č. X lihoviny · stav“, pod cenou „+ částka lihoviny“, ve sloupci Doklady i faktury S&V (označené „· lihoviny“).
- Detail objednávky: u původní objednávky informace „Lihoviny z této objednávky dodává a fakturuje S&V STOCK s.r.o. jako objednávku č. X“ s tlačítkem, u objednávky lihovin „Tato objednávka je součástí objednávky č. Y“.

## [1.20.1] - 2026-11-26

### Opraveno
- Nastavení: lišta „Uložit nastavení“ už není plovoucí (sticky) – způsobovala zaseknutí vykreslování stránky v Chrome.

## [1.20.0] - 2026-11-26

### Změněno
- **Nový vzhled nastavení** (Bombora → B2B Agent): záložky Přehled · Partneři a registrace · Doručení lihovin · Eurofaktura a doklady · S&V STOCK · Nástroje; sekce v kartách, barvy webu, plovoucí lišta „Uložit nastavení“ (ukládá všechny záložky najednou), poslední otevřená záložka se pamatuje. Přehled ukazuje stav modulů (platba na fakturu, doklady v Můj účet, S&V STOCK, čekající registrace) s odkazy.
- S&V STOCK: když už Eurofaktura k objednávce vystavila fakturu, box před rozdělením upozorní a po rozdělení zapíše do poznámky kontrolní seznam ručních kroků (opravný daňový doklad na lihoviny + příjemka na sklad).

## [1.19.0] - 2026-11-26

### Přidáno
- S&V STOCK: tlačítko **„Vrátit do původní objednávky“** u objednávky lihovin (s potvrzením). Položky (vč. příznaku odečtení skladu) a případně přesunutý poplatek za dopravu se vrátí do původní objednávky, ta se přepočítá a znovu synchronizuje s Eurofakturou – fakturuje Bombora group. Objednávka lihovin jde do koše (bez e-mailů, bez webhooku Eurofaktury, sklad beze změny). Poznámka upozorní na fakturu pro S&V k stornu, nahrané faktury S&V a objednaný Messenger.
- U objednávky jen označené jako S&V (nerozdělené) tlačítko **„Zrušit označení S&V“** – doklady z Eurofaktury se zákazníkovi opět zobrazí.

## [1.18.0] - 2026-11-26

### Přidáno
- **Modul „Lihoviny přes S&V STOCK“** (Bombora → B2B Agent → sekce 5, výchozí vypnuto; nouzově `ZG_B2B_SV_DISABLE` ve wp-config.php). Metabox „S&V STOCK – lihoviny“ v detailu objednávky:
  - **Rozdělit objednávku**: lihoviny z kategorií S&V se přesunou do nové propojené objednávky stejného zákazníka (bez e-mailů, bez druhého odečtení skladu, stav a datum platby převzaté). Původní objednávka se přepočítá a znovu synchronizuje s pluginem Eurofaktura.cz. Objednávka jen s lihovinami se pouze označí.
  - Objednávka lihovin se **neposílá pluginu Eurofaktura.cz** (blokovaný webhook). Zákazník u ní **nikdy nevidí doklady z Eurofaktury**.
  - **Vystavit v Eurofaktuře**: faktura Bombora → S&V přes API (odběratel S&V, volitelně pole skladu S&V, ceny 1:1 z objednávky, bez dopravy); PDF přijde e-mailem ke kontrole.
  - **Faktura S&V pro zákazníka**: nahrání PDF s číslem, volitelně e-mail zákazníkovi s přílohou; zobrazí se v Můj účet (sloupec Doklady i detail objednávky). Mazání nahraných faktur.
  - **Messenger**: „Objednat Messenger“ (API importParcel – vyzvednutí u S&V v Kladně, balíky podle hmotnosti, kontrola věku, kód VO-číslo), číslo zásilky a sledování, poznámka zákazníkovi s odkazem na sledování, „Štítky PDF“ (printLabels) a e-mail S&V k expedici se štítky (kopie vám). Testovací prostředí Messengeru je ve výchozím stavu zapnuté.

## [1.17.0] - 2026-11-26

### Změněno
- Můj účet → Objednávky (CZ+EN):
  - Sloupec „Celkem“ ukazuje jen cenu, bez textu „za N položek“.
  - Nový sloupec **„Doklady“** před „Akce objednávky“: jedno tlačítko ke stažení PDF pro každý doklad objednávky (faktura, opravný doklad, proforma), s číslem dokladu. Stornovaný doklad je šedý, přeškrtnutý, s označením „(storno)“. Doklady už se nepřidávají mezi akce objednávky.
  - Objednávky, u kterých se doklady z Eurofaktura.cz ještě nenačetly (např. starší než 45 dní), se po zobrazení seznamu načtou na pozadí a objeví se při příští návštěvě.

## [1.16.1] - 2026-11-26

### Opraveno
- Proforma se vytváří jen u objednávek s platbou na fakturu. Dřív šlo tlačítkem „Vytvořit proformu“ spustit vytváření i u jiné platby (např. převodem) a při chybě se opakovaně plánovaly další pokusy; ty se teď u jiných plateb ukončí bez akce.

## [1.16.0] - 2026-11-26

### Změněno
- **Doklady z Eurofaktura.cz jsou samostatný zapínatelný modul**: Bombora → B2B Agent → „4. Modul: Doklady z Eurofaktura.cz v Můj účet“ (výchozí stav **vypnuto**). Vypnutý modul nevolá Eurofakturu, nenačítá doklady, ruší své naplánované úlohy a zákazníci vidí doklady jako před verzí 1.15.0 (proforma / faktura z platby na fakturu). Uložené seznamy dokladů zůstávají pro opětovné zapnutí.
- Stav modulu v nastavení: zapnuto / vypnuto / plugin Eurofaktura.cz není aktivní nebo připojený / pozastaveno po chybách.

### Přidáno
- Nouzové vypnutí bez administrace: `define( 'ZG_B2B_EF_DOCS_DISABLE', true );` ve `wp-config.php`.
- Pojistka: po 5 chybách Eurofaktury za sebou (bez odpovědi / HTTP 5xx / výjimka) se volání na 30 min pozastaví, zapíše se do logu `zg-b2b-eurofaktura`.
- Výjimky z pluginu Eurofaktura.cz se zachytávají – chyba v něm neshodí Můj účet ani administraci objednávky.

## [1.15.0] - 2026-11-26

### Přidáno
- **Doklady z pluginu Eurofaktura.cz v Můj účet** (CZ+EN): faktury a opravné daňové doklady vystavené přes oficiální plugin Eurofaktura.cz (webhooky) se zobrazují v detailu objednávky v bloku „Doklady“ a jako akce v seznamu objednávek.
  - Seznam dokladů se načítá stejnou akcí jako metabox pluginu Eurofaktura (`order.refresh`) a ukládá se k objednávce (`_zg_ef_docs`): 2 min po změně stavu objednávky, každých 30 min (objednávky za 45 dní; s fakturou jednou za 6 h) a při otevření detailu objednávky (pokud je seznam starší než 10 min).
  - PDF se stahuje přes chráněný odkaz webu (přihlášený vlastník + klíč objednávky + ID dokladu, který k objednávce patří) a streamuje se z Eurofaktury (`document.pdf`) bez ukládání na disk. Veřejný odkaz Eurofaktury („Otevřít link“) zákazník nevidí.
  - Stornovaná faktura: štítek „stornováno“, přeškrtnutý název, nezobrazuje se v akcích seznamu objednávek. Výdejky a objednávky zákazníka se nezobrazují.
- Platba na fakturu: faktura k proformě se nejdřív hledá v dokladech pluginu Eurofaktura.cz, až pak přes API (`SalesInvoiceList`).

### Změněno
- Metabox objednávky přejmenován na **„B2B doklady (Můj účet)“** (odlišení od metaboxu „Eurofaktura.cz“): přehled dokladů, které vidí zákazník, čas načtení a tlačítko „Načíst doklady“. Část s proformou se zobrazuje jen u platby na fakturu.
- Proforma zůstává z B2B Agenta (plugin Eurofaktura.cz proformy nevytváří); po vystavení faktury ji v Můj účet nahradí faktura.

## [1.14.0] - 2026-11-26

### Změněno
- Můj účet – všechny úpravy v pop-upu:
  - Adresy → „Upravit“ u hlavní firmy otevře fakturační a kontaktní údaje (standardní formulář WooCommerce vč. zámků B2B) v pop-upu. Přímý odkaz `/…/adresa/billing/` i chyba při uložení zobrazí přehled Adres s otevřeným oknem.
  - Detaily účtu: přehled (jméno, zobrazované jméno, e-mail, heslo) s tlačítky „Upravit údaje“ a „Změnit heslo“ – formulář WooCommerce v pop-upu; při chybě se okno znovu otevře.

## [1.13.1] - 2026-11-26

### Opraveno
- Pokladna: po úpravě adresy a obnovení stránky se pod uloženou adresou zobrazovala pole adresy (animace WooCommerce „Doručit na jinou adresu“ je znovu rozbalila). Stav polí se nyní vynutí i po inicializaci pokladny.

### Změněno
- Pop-up úpravy adresy: tlačítko **„Uložit adresu“** (místo „Hotovo – použít adresu“) – zkontroluje povinná pole, adresu hned uloží a okno zavře; text v okně upraven.

## [1.13.0] - 2026-11-26

### Změněno
- Doručovací adresa: pole firmy se jmenuje **„Název podniku“** (nápověda: restaurace, kavárna, vinotéka, obchod nebo firma) a je **povinné** – v pokladně, v Můj účet → Adresy i v B2B Dashboardu.
- Název podniku = název uložené adresy: úprava v pop-upu v pokladně přejmenuje i uloženou adresu; nová adresa uložená z pokladny se pojmenuje podle názvu podniku (samostatné pole „Název pobočky“ v pokladně odstraněno).

## [1.12.1] - 2026-11-26

### Opraveno
- Pop-up úpravy adresy v pokladně se zobrazoval jen v pravém sloupci (šablona dávala poslednímu prvku formuláře `position: sticky`); nyní přes celou obrazovku.

## [1.12.0] - 2026-11-26

### Změněno
- Pokladna: úprava uložené doručovací adresy („Upravit adresu“) se otevírá v **pop-upu** (stejné okno jako v Můj účet → Adresy). Změny se ukládají automaticky, okno zavře „Hotovo – použít adresu“, křížek, kliknutí mimo okno nebo Esc. Na mobilu se okno vysouvá zespodu. Zadání nové adresy („Jiná adresa“) zůstává přímo v pokladně.

## [1.11.3] - 2026-11-26

### Změněno
- Pokladna – úprava doručovací adresy je zřetelný editační panel: tyrkysový rámeček, hlavička „Upravujete adresu: [pobočka]“ s informací, že se změny ukládají automaticky, křížek pro zavření a dole tlačítko „Hotovo – použít adresu“ se stavem ukládání. Nová adresa má hlavičku „Nová doručovací adresa“.

## [1.11.2] - 2026-11-26

### Změněno
- Pokladna: „Fakturační údaje firmy mění provozovatel webu – napište nám.“ (místo „velkoobchod“).
- Pole úpravy / zadání doručovací adresy se zobrazují hned pod výběrem doručovací adresy (dřív až pod kontaktní osobou v dalším bloku).

## [1.11.1] - 2026-11-26

### Změněno
- Pokladna: odstraněn nadpis „Fakturovat na firmu“ (výběr firmy je přímo pod „Fakturační údaje“).

## [1.11.0] - 2026-11-26

### Přidáno
- Můj účet → nová položka menu **„Kontaktní osoby“** (vedle Adres; CZ `/muj-ucet/kontaktni-osoby/`, EN `/en/my-account/contact-persons/`): přehled kontaktních osob, přidání a úprava v pop-upu, mazání. V pokladně odkaz „Spravovat kontaktní osoby“.

### Změněno
- Sekce kontaktních osob přesunuta ze stránky Adresy do vlastní položky menu.

### Opraveno
- Pokladna: zbytečná mezera a dvojitá čára mezi fakturačními údaji a doručovací adresou.

## [1.10.1] - 2026-11-26

### Opraveno
- Pokladna (mobil): počet v závorce („(1 firma)“, „(3 adresy)“) se nezalamuje na dva řádky.

## [1.10.0] - 2026-11-26

### Přidáno
- Pokladna – nový blok **„Kontaktní osoba“** (příjemce zásilky): výběr z uložených kontaktních osob (rozbalovací seznam jako u firem/adres) nebo **nová osoba** (jméno, příjmení, telefon) s volbou „Uložit do mých kontaktních osob“. Příjemce se zapíše do doručovacího jména a telefonu objednávky – i u „Stejná jako fakturační adresa“ (doručovací adresa se doplní z fakturační).
- Seznam kontaktních osob se při prvním použití naplní z kontaktu účtu a uložených doručovacích adres; v Můj účet → Adresy je přehled s mazáním.

### Změněno
- Fakturace: kontaktní údaje účtu (jméno, příjmení, telefon, e-mail) se v pokladně nezobrazují vůbec (zobrazí se jen, pokud chybí povinný údaj).
- Doručovací adresa: místo řádku s kontaktem tlačítko „Upravit adresu“; jméno a telefon v polích adresy řídí blok „Kontaktní osoba“.

### Opraveno
- Mobil: pokladna „ujížděla“ do strany – iOS zvětšoval stránku při kliknutí do pole s písmem 15 px; pole mají na mobilu 16 px, delší texty se zalamují a vodorovné přetečení je oříznuto.

## [1.9.0] - 2026-11-26

### Změněno
- Pokladna – výběr firmy i doručovací adresy ve stylu výběru dopravy: nahoře **zvolená položka** (zvýrazněná, tyrkysový pruh vlevo), pod ní rozbalovací řádek **„Fakturovat na jinou firmu (N firem)“ / „Doručit na jinou adresu (N adres)“** s ikonou a šipkou; po výběru se seznam sbalí. Nahrazuje odkaz „Vybrat jinou firmu“.

## [1.8.3] - 2026-11-26

### Změněno
- Pokladna: „Vybrat jinou firmu“ v rámečku s pozadím (jako kontaktní osoba).
- Změny kontaktních údajů (jméno, telefon, e-mail) a údajů uložené doručovací adresy se **ukládají hned** (AJAX, bez nutnosti kliknout „Hotovo“); stav „Ukládám… / ✓ Uloženo“ se zobrazí u výrazného tlačítka **Hotovo pod poli** (dřív nenápadně nahoře).

## [1.8.2] - 2026-11-26

### Změněno
- Pokladna: vidět je jen zvolená firma; ostatní firmy účtu se zobrazí až po kliknutí na „Vybrat jinou firmu“ a po výběru se seznam zase sbalí (prevence fakturace na špatnou firmu).

## [1.8.1] - 2026-11-26

### Opraveno
- B2B Dashboard: detail zákazníka skončil chybou (nenačtená třída tabulky).

## [1.8.0] - 2026-11-26

### Přidáno
- **B2B Dashboard** (Bombora → B2B Dashboard, oprávnění `manage_woocommerce`): přehled zákazníků (WP_List_Table) – stav účtu, hlavní a další firmy, doručovací adresy, počet objednávek / poslední objednávka / útrata, platba na fakturu, registrace; filtry (registrace / firmy ke schválení, schválení, zamítnutí), vyhledávání (jméno, e-mail, telefon, firma, IČO, DIČ), počet na stránku. Souhrnné dlaždice: registrace a firmy ke schválení, schválení partneři, proformy čekající na úhradu. Počet čekajících v bublině menu.
- **Detail zákazníka** na jedné stránce: stav účtu (rychlé schválení / zamítnutí), platba na fakturu, interní poznámka, kontaktní osoba, hlavní firma, další firmy (schválení, faktura, úpravy), doručovací adresy (úpravy, výchozí, smazání, přidání), posledních 15 objednávek s firmou a doručením. Odkaz „B2B detail“ v seznamu uživatelů.

### Změněno
- Pokladna: výběr firem i doručovacích adres je vždy vidět; pod ním řádek **Kontaktní osoba** (jméno · telefon · e-mail, u doručení jméno · telefon) s tlačítkem „Změnit údaje“, které rozbalí pole pro úpravu.

## [1.7.0] - 2026-11-26

### Přidáno
- Pokladna: fakturační údaje (firma + kontaktní osoba, telefon, e-mail) a doručovací adresa se zobrazují jako **sbalený souhrn** s tlačítkem „Změnit údaje“; po rozbalení výběr firmy / adresy a pole pro změnu jména, telefonu a e-mailu. Neúplné údaje nebo chyba při odeslání → automaticky rozbaleno.
- **Platba na fakturu schvalovaná pro každou firmu zvlášť** (profil zákazníka → Další firmy účtu → sloupec „Faktura“). U hlavní firmy platí dosavadní nastavení účtu. Dostupnost platební metody se řídí firmou vybranou v pokladně (filtr `zg_b2b_invoice_allowed`).

### Změněno
- Odebrání firmy: jen firmy bez objednávek (podle ID firmy / IČO / DIČ v objednávkách); v účtu musí zůstat alespoň jedna schválená firma. Odebrat lze i hlavní firmu – hlavní se pak stane další schválená firma.

## [1.6.3] - 2026-11-26

### Opraveno
- Pokladna: při skrytém IČO se skryje i tlačítko „Načíst údaje z ARESu“ (WPify).

## [1.6.2] - 2026-11-26

### Změněno
- Doručovací adresa: **Název pobočky** je povinný a slouží zároveň jako název firmy v doručovací adrese (`shipping_company`, i u dříve uložených adres); pole „Název firmy“ z formuláře odstraněno.
- Výběr země v pop-upech ve stylu webu (selectWoo), zaškrtávací pole „Použít jako výchozí“ / „Uložit adresu“ ve stylu webu.
- Zákazník může odebrat i schválenou další firmu (bez schválení administrátorem).
- Pokladna: údaje, které zákazník nemůže změnit (název firmy, IČO, DIČ a při více firmách i sídlo), se nezobrazují jako pole – jsou v kartě firmy nad formulářem (u jedné firmy jen souhrn bez volby).
- Seznam objednávek (Můj účet i administrace): sloupce **Firma** (fakturace) a **Doručení** (název pobočky / doručovací adresy).

## [1.6.1] - 2026-11-26

### Přidáno
- Anglický název a popis webu (Bombora → B2B Agent → „Název webu – EN“) pro EN verzi – titulky stránek a e-maily. WPML „Blog Title“ na tomto webu k překladu nenabízí. Registrace do WPML z 1.6.0 odstraněna.

## [1.6.0] - 2026-11-26

### Přidáno
- **Více firem v jednom účtu.** Můj účet → Adresy → „Firmy a fakturační údaje“: hlavní firma (fakturační adresa účtu) + další firmy. Zákazník přidá firmu v pop-upu (IČO → ARES, DIČ → VIES), firma čeká na schválení, administrátorovi přijde e-mail. Žádost lze zrušit; schválenou firmu mění / odebírá jen administrátor.
- **Schvalování firem:** Uživatelé → „Firmy ke schválení“, počet v bublině menu a upozornění; v profilu zákazníka tabulka firem (úprava údajů, stav, smazání, přidání firmy administrátorem). Zákazníkovi odejde e-mail při schválení / zamítnutí (v jeho jazyce).
- **Pokladna:** „Fakturovat na firmu“ (jen schválené firmy, předvybraná naposledy použitá). Vybraná firma vyplní fakturační údaje objednávky (firma, IČO, DIČ, sídlo) → proforma / faktura v Eurofaktuře na tuto firmu. Profil účtu (hlavní firma) se objednávkou nepřepíše. U objednávky meta `_zg_b2b_company_id` / `_zg_b2b_company_label`.
- Firmy a doručovací adresy jsou nezávislé.
- Název a popis webu se registrují do WPML (doména „WP“) pro překlad do EN.

## [1.5.6] - 2026-11-25

### Opraveno
- „Použít jako výchozí doručovací adresu“ na konci formuláře i se šablonou webu, která řadí pole přes CSS `order`.

## [1.5.5] - 2026-11-25

### Opraveno
- Pořadí polí ve formuláři adresy: název pobočky nahoře, „Použít jako výchozí“ až na konci (WooCommerce řadí pole podle priority).

## [1.5.4] - 2026-11-25

### Změněno
- Přidání a úprava doručovací adresy v **pop-up okně** přímo na stránce Adresy (bez přechodu na jinou stránku). Zavření křížkem, tlačítkem Zrušit, klávesou Esc nebo kliknutím mimo okno; na mobilu se okno vysune zespodu. Při chybě validace se okno po odeslání znovu otevře s vyplněnými údaji a chybovou zprávou. Bez JavaScriptu zůstává formulář na samostatné stránce.

## [1.5.3] - 2026-11-25

### Změněno
- Nastavení přesunuto z menu WooCommerce pod **Bombora → B2B Agent** (bez Bombora Manageru zůstává pod WooCommerce). Adresa stránky `admin.php?page=zg-b2b` beze změny.

## [1.5.2] - 2026-11-25

### Opraveno
- Tlačítka adres přebíjela pravidla šablony pro formuláře v Můj účet (tyrkysové pozadí) – vyšší specificita.
- Styly a skripty adres se načtou i při přeloženém endpointu (např. `/muj-ucet/adresa/`).
- Adresy ve dvou sloupcích (na mobilu v jednom).

## [1.5.1] - 2026-11-25

### Změněno
- Doručovací adresy jsou přímo v Můj účet → **Adresy** (fakturační adresa + adresář poboček na jedné stránce); samostatná záložka „Doručovací adresy“ zrušena, staré odkazy přesměrují. „Doručovací adresa → Upravit“ upraví výchozí adresu adresáře.
- Tlačítka adres v designu webu: obrysová „Upravit“ / „Nastavit jako výchozí“, tmavé „Přidat doručovací adresu“ / „Uložit“, červené obrysové „Smazat“; akční formuláře bez rámečku karty.

## [1.5.0] - 2026-11-25

### Přidáno
- **Doručovací adresy (pobočky)**: Můj účet → Doručovací adresy (více adres s názvem, výchozí adresa), výběr adresy v pokladně pod fakturačními údaji, automatické „Doručit na jinou adresu“, uložení nové adresy z pokladny.
- Adresa se eviduje po polích (`shipping_*` – firma, jméno, ulice, PSČ, město, země, telefon) pro WMS a dopravce; název pobočky je samostatná meta objednávky `_bombora_shipping_address_label` a zobrazuje se zvlášť (admin, e-maily, Můj účet).
- Výchozí adresa adresáře se synchronizuje s doručovací adresou v profilu WooCommerce.
- Překlady EN (en_US, en_GB).
- Release přes GitHub Actions + Bombora Manager.

### Změněno
- Plugin přejmenován na **Bombora B2B Agent**, složka `zg-b2b` → `bombora-b2b-agent` (převod přes Bombora Manager). Text domain `zg-b2b`, nastavení a meta klíče beze změny.
