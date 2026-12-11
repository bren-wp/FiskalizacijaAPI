# Generiranje UBL 2.1 dokumenata

UblDocumentBuilder podržava ograničeni profil domaćih EUR računa (380) i odobrenja (381), za PDV kategoriju S sa stopama 5, 13 i 25 % te eksplicitne kategorije Z, E i AE s 0 %. Iznosi se računaju u cijelim centima, PDV se zaokružuje po poreznoj skupini. Količine su pozitivni cijeli brojevi ili decimalni nizovi s najviše tri decimale (do 100000); cijene su pozitivne u centima. Neto stavke zaokružuje se na cent metodom half-up prije grupiranja PDV-a. PHP float ulaz nije dopušten. Odobrenje ima pozitivne iznose i obveznu referencu izvornog računa.

Instancirajte HrSchematronValidator s lokalnim Java/Saxon HE runtimeom i proslijedite ga konstruktoru UblDocumentBuilder. Metode buildInvoice(array $data) i buildCreditNote(array $data) vraćaju XML tek nakon XSD i HR Schematron provjere.

Ulazna polja:
- id, profile, issueDate (YYYY-MM-DD), issueTime (hh:mm:ss), operatorOib, operatorName.
- supplier i customer: oib, name, street, city, postalCode.
- Račun: dueDate i iban za bankovni prijenos.
- Odobrenje: originalId, originalDate.
- lines: lista stavki, svaka s name, quantity, unitPriceCents, vatRate, unitCode i kpd. Opcionalni vatCategory zadano je S; za kategoriju Z obvezno je vatCategory='Z' i vatRate=0.

Ovo nije opći EN16931 generator: nema predujmova, drugih poreznih kategorija, posebnih poreznih režima, količina iznad tri decimale, drugih valuta ni potpisivanja. Provjerite poslovni smisao, IBAN i stvarne identitete stranaka u pozivajućoj aplikaciji. Ne šalje dokumente prema Poreznoj upravi niti AMS/MPS-u.

Kategorija Z/HR:Z nije oslobođenje E, prijenos porezne obveze AE ili neoporeziva prodaja O. Pozivatelj mora utvrditi pravnu osnovu primjene nulte stope; generator ne klasificira robu ili usluge automatski. Mješoviti S/Z dokumenti imaju zasebne porezne skupine, uz nulti iznos PDV-a skupine Z. Ostali režimi ostaju nepodržani.


Za ograničene E/HR:E i AE/HR:AE profile navedite vatRate=0, vatCategory, vatExemptionReasonCode i vatExemptionReason na svakoj stavci. E podržava VATEX-EU-132 i VATEX-EU-132-1A do 1Q; AE zahtijeva VATEX-EU-AE. Tekst i kod moraju biti jednaki unutar iste kategorije, jer se u F2 ugovoru prenose na razini porezne skupine. Nema automatskog određivanja prava na oslobođenje ili prijenos porezne obveze. S, Z, E i AE imaju odvojene osnovice, a E i AE nulti iznos PDV-a. Drugi VATEX kodovi, tekstualni razlozi bez koda, različiti razlozi unutar kategorije i ostali porezni režimi nisu podržani u ovom ograničenom profilu.


### VATEX šifrarnik i HR proširenje

HrVatex::codes() vraća svih 59 kanonskih velikih VATEX šifri iz oba pohranjena F2 XSD ugovora. HrVatex::classify($code) vraća code, family, category (null ako nije određena u ovom profilu) i supportedDomestic. Prepoznavanje nije pravna potvrda niti dozvola slanja; aktivni domaći profil i dalje dopušta samo E/132 i AE (VATEX-EU-AE). Posebni režimi, uvoz, izvoz, isporuke unutar EU i strane nacionalne šifre ostaju blokirani. Koristi se točna kanonska velika šifra. Kategorijski odnosi provjereni su i prema https://docs.peppol.eu/poacc/billing/3.0/2026-Q4/codelist/vatex/; ne uvoze se šifre izvan lokalnih ugovora. Generator za E uključuje HRFISK20Data/HRTaxTotal radi HR-BR-26. To ne predstavlja punu EN16931 ili pravnu verifikaciju.

### Osnovna količina cijene (BT-149/150)

Stavka može sadržavati opcionalni `priceBaseQuantity` (pozitivan cijeli broj ili decimalni niz do tri decimale, najviše 999999.999) i opcionalni `priceBaseUnitCode` jednak `unitCode`. `unitPriceCents` tada predstavlja cijenu za tu osnovnu količinu. Bez osnovne količine vrijedi postojeća cijena za jednu jedinicu. Neto stavke računa se kao količina × cijena / osnovna količina uz jedno half-up zaokruživanje na cent. Neto i bruto dokumenta ograničeni su na 999999999999.99 EUR, kao u mapperu. Bez automatske pretvorbe mjernih jedinica ili float aritmetike.

### Fiksni popusti i troškovi na razini dokumenta (BG-20/21)

Opcionalni `adjustments` sadrži do 1000 zapisa: `charge` (bool), `amountCents` (pozitivan int), `vatRate`, `vatCategory` (S, Z, E ili AE), `reason` (tekst) i opcionalni `reasonCode` (samo popust, UNTDID5189 prema F2 XSD). Kategorija mora postojati na stavci; popusti ne smiju prekoračiti zbroj stavki skupine. Neto stavki ostaje nepromijenjen, porezna osnovica se umanjuje za popuste i uvećava za troškove, PDV se zaokružuje po prilagođenoj skupini. E/AE prilagodbe nasljeđuju izričitu poreznu kategoriju i VATEX kod/tekst skupine stavki; zaseban porezni razlog prilagodbe nije dopušten. Komercijalni razlog troška ostaje u izvornom UBL-u jer F2 DokumentTrosak nema polje za njega.

### Postotne i stavkovne prilagodbe

Za postotni popust ili trošak navedite uz postojeći `amountCents` i `percent` (int ili decimalni niz s najviše dvije decimale, 0.01–100) te `baseCents` (int). Oba su obvezna zajedno. Osnovica mora biti jednaka početnom netu stavke ili zbroju neto stavki pripadajuće skupine prije dokumentnih prilagodbi. Iznos se provjerava egzaktnim half-up obračunom u baznim bodovima. Stavka može imati vlastiti `adjustments` (do 100 zapisa; ista polja osim vatRate/vatCategory, koja nasljeđuje od stavke). Neto stavke uključuje stavkovne prilagodbe, dokumentni popusti/troškovi se računaju zasebno. Podržani su S/Z/E/AE, fiksne i postotne prilagodbe bez sekvencijalnog ukamaćivanja ili pretvorbe mjernih jedinica. Izvorni UBL zadržava sve detalje; F2 ugovor prenosi samo neto stavke i dokumentne prilagodbe bez postotka/osnovice. Cijena artikla ostaje izvorna.

Dokumentni E/AE popusti i troškovi zadržavaju nultu stopu i prilagođenu zasebnu poreznu osnovicu; HR raspodjela (kada postoji E) odražava iste iznose. Komercijalni razlog popusta/troška nije VATEX razlog. Za E/AE dokumentne troškove oba F2 ugovora prenose i porezni razlog/kod; za dokumentne popuste porezni razlog ostaje na pripadajućoj poreznoj skupini. Stavkovne prilagodbe nasljeđuju porezni profil stavke. Ne uvodi se automatska pravna klasifikacija.

### Zasebni O/HR:O profil (samo UBL)

Izričito postavite `outOfScope => true` na dokumentu, `vatCategory => 'O'`, `vatExemptionReasonCode => 'VATEX-EU-O'` i isti valjani `vatExemptionReason` na svim stavkama. Nemojte navoditi `vatRate` (ni 0); u XML-u nema Percent niti PartyTaxScheme PDV identifikatora. Domaći OIB ostaje u EndpointID i pravnom identifikatoru PartyLegalEntity/CompanyID, ne u PDV identifikatoru. O ima jedinu poreznu skupinu HR:O i iznos poreza nula. Miješanje kategorija i implicitno aktiviranje O nisu podržani. Fiksne i postotne dokumentne i stavkovne prilagodbe dopuštene su u zasebnom O profilu; na dokumentnim prilagodbama navodi se vatCategory O, bez vatRate. VATEX profil nasljeđuje se iz skupine. Ovo je ograničeni UBL profil, ne potvrda prava na porezni tretman ili F2 prihvat. EN16931 BR-O-02, BR-O-05 i BR-O-11: https://docs.peppol.eu/poacc/billing/3.0/2026-Q4/rules/ubl-tc434/. K/G i posebne HR kategorije nisu aktivirane.

Identifikacija O profila: isti OIB u EndpointID i PartyIdentification/ID (schemeID 9934) te PartyLegalEntity/CompanyID, bez PartyTaxScheme. Tehnička specifikacija Porezne uprave, dokument 222, odjeljak 3.1.3.10, opisuje alternativne izvore identifikatora izdavatelja kod O dokumentnih troškova. Za primatelja odjeljak 3.1.3.11 ne daje jednako izričitu alternativu. F2 aktivacija ostaje blokirana; izvor: https://porezna.gov.hr/fiskalizacija/api/dokumenti/222.

### Ograničeni prekogranični UBL profili K/G

`crossBorder` izričito K (HR→AT/BE/DE/DK/EE/FI/LU/PL/PT/SI) ili G (HR→CH). Sve stavke imaju istu kategoriju, stopu 0, VATEX-EU-IC odnosno VATEX-EU-G i jednak tekst razloga. Kupac nema polje oib, nego country, endpointScheme='0088', endpointId (GLN s kontrolnom znamenkom), name, street, city, postalCode. Za K obvezan vatId države kupca (AT, BE, DE, DK, EE, FI, LU, PL, PT, SI) s kontrolnom znamenkom; G profil zasad ne prihvaća vatId kupca. Obvezni deliveryCountry (jednak državi kupca) i deliveryDate (valjan datum). Ne podržava druge države ni mješovite kategorije. Provjera formata nije provjera registracije u VIES/GLN registru ni dokaz isporuke/izvoza. F2 mapiranje ostaje blokirano. Referenca: EN16931 BR-IC-02/11/12 i BR-G-02/05/10, https://docs.peppol.eu/poacc/billing/3.0/2026-Q4/rules/ubl-tc434/.

EuropeanVatIdentity centralizira izvanmrežne provjere GLN i AT/BE/DE/DK/EE/FI/LU/PL/PT/SI PDV formata i kontrolnih znamenki. Ne normalizira nekanonske identifikatore i odbija nepodržane države. EU nacionalni formati: https://taxation-customs.ec.europa.eu/taxation/vat/vat-directive/vat-identification-numbers_en. DE koristi ISO 7064 MOD 11,10; AT ponderirani decimalni zbroj s konstantom 4; SI zadržava postojeći MOD 11 profil. To nije provjera registracije u VIES-u. K/G dopuštaju fiksne i postotne stavkovne i dokumentne prilagodbe s odgovarajućom jedinstvenom kategorijom i stopom 0. Dokumentni VATEX razlog nasljeđuje se iz skupine. Izračun se provjerava u centima kao za postojeće profile; F2 blokada ostaje.

### VIES format i eksplicitna mrežna provjera

EuropeanVatIdentity::viesPrefixes() pokriva 27 EU prefiksa i XI; assertViesFormat(prefix, vatId) provjerava sintaksu s prefiksom bez automatske normalizacije. To nije nacionalna kontrolna znamenka niti proširenje K UBL generatora: supportedCountries() obuhvaća AT/BE/DE/DK/EE/FI/LU/PL/PT/SI. EL je VIES prefiks Grčke, XI je poseban prefiks Sjeverne Irske za robu, GB nije podržan. Ograničeni obrasci slijede tablicu 4.8 VIES Traders Manual (https://www.revenue.ie/en/tax-professionals/tdm/value-added-tax/vat-information-exchange-system-VIES/vies-traders-manual.pdf); rijetke nacionalne varijante mogu zahtijevati dodatnu provjeru.

ViesClient::check(prefix, vatId) je eksplicitna mrežna operacija prema https://ec.europa.eu/taxation_customs/vies/services/checkVatService. Šalje samo prefiks i broj, vraća korelirani countryCode, vatNumber, requestDate i valid; ne pohranjuje ime/adresu niti automatski poziva servis pri generiranju UBL-a. HTTPS s provjerom certifikata i hosta, bez preusmjeravanja ili proxyja, 5 s connect/20 s ukupni timeout, maksimalno 64 KiB odgovora. Transportne greške, SOAP fault i neusklađeni XML bacaju iznimku, ne vraćaju valid=false. Ne radi automatske ponovne pokušaje. Pozivatelj mora odobriti mrežno slanje, čuvati potrebne dokaze i zasebno potvrditi poslovne uvjete. Basic checkVat ne daje identifikator konzultacije; zasebni checkApprox zahtjev opisan je niže. Izravno preuzimanje službenog WSDL-a nije potvrđeno u ovom ciklusu; parser je prema javno dokumentiranom checkVat profilu. Testovi su lokalne sintetičke poruke, bez stvarne VIES potvrde. https://europa.eu/youreurope/business/finance-and-tax/vat/check-vat-number-vies/index_en.htm

### Prošireni nacionalni checksum i checkVatApprox

Lokalni K profil uključuje BE (MOD 97), DK (ponderirani MOD 11), EE (ponderirani MOD 10), FI (ponderirani MOD 11), LU (MOD 89), PL (ponderirani MOD 11), PT (ponderirani MOD 11), uz postojeće AT/DE/SI. Ograničeni algoritmi provjeravaju kontrolnu znamenku, ne dodjelu broja, pravni status ni sve posebne nacionalne varijante. Referentni opis algoritama: https://iso2.com/check-digits/eu-vat-number/; nacionalni formati: https://www.vero.fi/en/businesses-and-corporations/taxes-and-charges/vat/international-commerce/vat-number/vat-numbers-issued-by-different-eu-countries/.

ViesClient::checkApprox(prefix, vatId, requesterPrefix, requesterVatId) koristi isti ograničeni HTTPS transport i eksplicitno šalje oba kanonska VAT identiteta. Pozivatelj mora biti ovlašten koristiti identifikator podnositelja. Ne šalje ime/adresu, ne čuva osobne podatke, vraća osnovni rezultat i requestIdentifier (null za prazan identifikator nevaljanog rezultata). Valjan odgovor bez identifikatora konzultacije odbija se u ovom ograničenom profilu. Odgovor ne potvrđuje vlasništvo identifikatora podnositelja niti podudarnost naziva/adrese. Službeni WSDL ponovno nije dostupan za izravno preuzimanje; implementacija slijedi javno dokumentiranu strukturu https://github.com/l22-io/vies-query/blob/main/docs/vies-api-specification.md, ne predstavlja pinani službeni ugovor. Stvarni autorizirani mrežni prihvat ostaje otvoren. CI testovi isključivo sintetički.
