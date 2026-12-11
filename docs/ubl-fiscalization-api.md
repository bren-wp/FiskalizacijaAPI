# UBL → F2 fiskalizacija

`UblFiscalizationMapper($hrValidator)->prepare($documents, $direction, $id, $copy, $key, $certificate)` priprema i potpisuje 1–100 UBL dokumenata. I = izlazni, U = ulazni. Pozivatelj određuje smjer, jedinstveni identifikator i indikator kopije. Izvorni UBL prolazi XSD i HR Schematron; iznosi se provjeravaju u centima. Podržan je ograničen domaći EUR profil 380/381, PDV S 5/13/25 i Z/HR:Z, E/HR:E, AE/HR:AE 0, pozitivne količine do tri decimale (najviše 999999.999), KPD CG i bankovni prijenos. Ne podržava druge porezne kategorije, predujmove ni proizvoljna UBL proširenja; odbija ih prije slanja. Podržano je isključivo provjereno HRFISK20Data/HRTaxTotal proširenje ovog profila. Potpisani SOAP prolazi službenu F2 XSD i kriptografsku provjeru. Metoda ne šalje podatke. Stvarni EDUC prihvat i potpuna EN16931 sukladnost nisu potvrđeni. Izvor: službeni eFiskalizacija XSD u resources/f2/contracts.

## Isporuka za koju nije izdan eRačun

`prepareUnissuedSupply($documents,$id,$copy,$key,$certificate)` koristi isti ograničeni profil i zaseban službeni eIzvještavanje ugovor (`Racun`, `StavkaRacuna`, `PrethodniRacun`, `valutaRacuna`, zaglavlje `IR`). Ulazni UBL služi kao interni prikaz podataka o isporuci, nije dokaz da je eRačun izdan ili dostavljen. Pozivatelj mora utvrditi da su zakonski uvjeti za ovu operaciju ispunjeni; generator ne provjerava dostupnost primatelja u AMS-u. Zahtjev je potpisan i XSD-validiran, ali nije poslan. Potpuna poslovna pokrivenost i stvarni EDUC prihvat nisu potvrđeni.

Generator i mapper koriste isti HrVatAmounts za cjelobrojni izračun neto stavke i PDV-a po skupini. Djelomične količine zaokružuju neto stavke half-up na cent; fiskalizacija i eIzvještavanje prenose točnu decimalnu količinu bez float pretvorbe. Ostale porezne kategorije i decimalne cijene iznad dvije decimale nisu uključene u ovaj profil.

Mapper provjerava međusobno podudaranje EN kategorije, HR oznake i stope PDV-a na svakoj stavci i poreznoj skupini. Z zahtijeva HR:Z i nultu stopu; iznos poreza mora biti nula. Ne pretvara E/AE/O ili druge kategorije u Z. Obje SOAP operacije zadržavaju zasebnu poreznu osnovicu i izvorne oznake kategorije. Primjena nulte stope zahtijeva pravnu provjeru integratora.


E i AE zahtijevaju isti eksplicitni VATEX kod i tekst na stavci i pripadajućoj skupini (ograničeni profil iz ubl-api.md). Mapper provjerava identičnost, izdvaja skupine prema kategoriji i stopi te prenosi razlogOslobodenja i tekstRazlogaOslobodenja prije HR oznake u oba F2 ugovora. F2 stavke ne imaju zasebna polja za te razloge. Nema gubitka različitih razloga: nepodudarni ulaz se odbija. Pravna primjenjivost i stvarni EDUC prihvat nisu potvrđeni.

HR raspodjela obvezna je za E; provjerava se jednakost HR i UBL skupina, ukupnog PDV-a, osnovica, razloga i valute. Dodatni ili ugniježđeni sadržaj HR proširenja izvan podržane strukture odbija se, bez tihog gubitka podataka. HrVatex klasificira pohranjeni kanonski šifrarnik, ali ne proširuje dopuštene pravne režime mrežnog slanja.

Podržana je opcionalna osnovna količina cijene (BT-149/150) u `cac:Price/cbc:BaseQuantity`: pozitivna do tri decimale, uz opcionalnu istovjetnu mjernu jedinicu. Oba F2 ugovora prenose `artiklOsnovnaKolicina` i, ako je navedena, `artiklJedinicaMjereZaOsnovnuKolicinu`. Neto iznos ponovno se izračunava egzaktnim cjelobrojnim omjerom; neusklađen iznos, jedinica ili nepodržana osnovna količina izvan cijene stavke odbijaju se prije potpisa.

### Popusti i troškovi dokumenta

Mapper podržava ograničeni BG-20/21 S/Z/E/AE profil iz ubl-api.md. Provjerava zbrojeve stavki, popusta, troškova, prilagođene osnovice, PDV i iznose za plaćanje. Oba F2 ugovora dobivaju DokumentPopust i DokumentTrosak u XSD redoslijedu te popust/trosak u DokumentUkupanIznos. Razlog i šifra popusta se prenose; komercijalni razlog troška nije dio F2 ugovora i ostaje u izvornom UBL-u. Za E/AE dokumentne prilagodbe provjerava potpunu jednakost poreznog profila, uključujući VATEX kod i tekst, s pripadajućom skupinom. DokumentTrosak prenosi tekstRazlogaOslobodenjaPdv i razlogOslobodenjaPdv; DokumentPopust zadržava porezni razlog na razini RaspodjelaPdv i komercijalni razlog na popustu. Različiti porezni razlozi se odbijaju.

Mapper provjerava i postotne te stavkovne S/Z/E/AE prilagodbe prema ubl-api.md. Ponovno izračunava svaki postotak i uspoređuje osnovicu s početnom osnovicom stavke/skupine, čak i ako bi druga osnovica dala isti zaokruženi iznos. U F2 se prenosi prilagođeni neto stavke, originalna neto cijena artikla i samo dokumentni popusti/troškovi zasebno. Postotak, osnovica prilagodbe i pojedinačne stavkovne prilagodbe nemaju zasebna polja u oba F2 XSD ugovora; integrator mora čuvati originalni UBL. Ugniježđene cjenovne prilagodbe i ostale nepodržane konstrukcije odbijaju se. Stvarni EDUC prihvat ovog profila nije potvrđen.

O/HR:O je zaseban UBL-only profil i mapper ga izričito odbija u obje F2 operacije. Lokalni F2 ugovori zahtijevaju OIBTip za izdavatelja i primatelja; ne izvodi se F2 porezni identifikator iz pravnog identifikatora bez potvrđene službene semantike. Nema pretvorbe O u Z ili dodavanja stope 0. Za K/G potrebna je dodatna potvrda identiteta stranih stranaka, isporuke i primjenjivosti F2 ugovora.

Dopuna prema tehničkoj specifikaciji Porezne uprave (dokument 222, odjeljci 3.1.3.10 i 3.1.3.11): za izdavatelja u posebnom slučaju O dokumentnog troška navedeni su EndpointID i PartyIdentification/ID kao alternativni izvori. Za primatelja nije dokumentirana ista zamjena. UBL generator sada uključuje oba identifikatora, ali F2 blokada ostaje i za O dokumente s popustima/troškovima. Potrebna je potvrda službenog mapiranja primatelja i ovlašteni EDUC prihvat, ne samo valjan XSD.

Zasebni ograničeni K/G UBL profili imaju vlastite strane identitete i podatke isporuke. Oba F2 mappera izričito ih odbijaju prije potpisa: pohranjeni F2 ugovori očekuju OIBTip, ne pretvaramo GLN ili strani VAT ID u OIB. Nema potvrde pravne primjenjivosti ili EDUC interoperabilnosti.

K profil proširen je na AT/DE/SI i K/G prilagodbe; mapiranje u oba F2 ugovora ostaje izričito blokirano. GLN i nacionalne kontrolne znamenke ne dokazuju registraciju ili vlasništvo identifikatora.
