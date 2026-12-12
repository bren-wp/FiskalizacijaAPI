# Fiskalizacija by Brendigo

![Fiskalizacija by Brendigo](docs/assets/fiskalizacija.svg)

![PHP](https://img.shields.io/badge/PHP-8.1%2B-777bb4?logo=php&logoColor=white) ![License](https://img.shields.io/badge/license-MIT-blue) ![Status](https://img.shields.io/badge/status-razvoj-orange)

PHP biblioteka za integraciju hrvatske fiskalizacije u poslovne aplikacije, s ciljem potpune podrške fiskalizaciji računa u krajnjoj potrošnji i fiskalizaciji eRačuna.

## Mogućnosti

- 🧾 F1.0: naslijeđeni modeli računa, XML/SOAP i izračun ZKI.
- 🔐 PKCS#12 certifikati i RSA-SHA256 XML potpis; integracijska verifikacija još potrebna.
- 📱 JIR i QR kod za provjeru računa.
- 🔗 F2.0: lokalna UBL/XSD i HR Schematron validacija, ograničeni generator računa i odobrenja, RSA XAdES potpis i SOAP klijent za službene F2 operacije. Stvarni EDUC prihvat i potpuna produkcijska sukladnost nisu potvrđeni.

## Instalacija iz izvornog koda

```bash
git clone https://github.com/bren-wp/FiskalizacijaAPI.git
cd FiskalizacijaAPI
composer install
```

PHP 8.1 ili noviji u okviru Composer ograničenja; preporuča se podržana PHP verzija. Potrebni su Composer, cURL, DOM, OpenSSL i GD. Paket nije oglašen kao objavljen na Packagistu.

## Struktura

```text
src/                 PHP biblioteka
  Generators/        Generirani XML modeli
  Metadata/          JMS XML metapodaci
tests/               Testovi
docs/                Dokumentacija i brending
  legacy/            Povijesne službene sheme i dokumenti
.github/workflows/   Automatizirana provjera
```

## Sigurnost i verifikacija

Ne pohranjujte privatne ključeve, certifikate ni lozinke u Git. Za integracijske testove koristite isključivo EDUC/DEMO certifikat i testne podatke. Produkcijska sukladnost nije potvrđena. Aktualne službene sheme i cjelovita F2.0 implementacija preduvjeti su stabilnog izdanja.

[Regulatorna matrica i službeni izvori](docs/usklađenost.md) · [Licencne obavijesti](NOTICE.md) · [Licenca](LICENSE)


### Obvezna autentifikacija odgovora (F1.0)

Za fiskalne zahtjeve preko `Fiskalizacija::sendSoap()` i `signAndSend()` potrebno je konfigurirati neovisno pribavljene **CIS aplikacijske certifikate za potpis odgovora**, zasebno za EDUC i PROD. TLS poslužiteljski certifikat i klijentski PKCS#12 nisu zamjena za njih.

```php
$api = new \Brendigo\Fiskalizacija\Fiskalizacija(
    $clientCertificatePath,
    $clientCertificatePassword,
    'TLS',
    true, // EDUC
    [$trustedCisCertificatePem]
);
```

Prilikom rotacije certifikata metoda `setTrustedCisCertificates([$currentPem, $nextPem])` prihvaća do četiri neovisno provjerena certifikata i koristi samo trenutno vremenski valjane. Neuspjela konfiguracija ne zamjenjuje prethodnu. Nakon rotacije uklonite povučene certifikate. Certifikate ne preuzimajte iz same SOAP poruke. Automatski dohvat, provjera opoziva i službena EDUC interoperabilnost još nisu potvrđeni.

Zahtjevi bez valjane konfiguracije i UUID-a odbijaju se prije slanja; odgovor s neispravnim potpisom ili drugim UUID-om odbija se prije povrata pozivatelju. Echo je samo provjera dostupnosti i podudarnosti teksta preko TLS-a. Niskorazinski `SoapClient` također zahtijeva politiku `setResponsePolicy(new FiscalResponsePolicy($certificates))`. Metode `parseResponse($xml, 200, $originalRequestXml)` sada zahtijevaju izvorni SOAP zahtjev i vraćaju `ResponseParser`, ne sirovi XML. `ResponseParser::getJir()` odbija neautentificirane odgovore. `getVerifiedJir()` eksplicitno provjerava proslijeđeni javni ključ i korelaciju, ali ne provjerava opoziv ni vremensku valjanost certifikata. `body()`, `document()` i `query()` služe za inspekciju kopija XML-a; sami nisu dokaz autentifikacije. Promjene su nekompatibilne s pozivateljima koji su očekivali sirovi XML ili JIR bez provjere. Navedena stroga politika trenutno je razvojni profil F1.0, ne potvrda potpune sukladnosti.

Službeni izvori: [tehnički podaci F1.0](https://porezna.gov.hr/fiskalizacija/gotovinski-racuni/tehnicki-podaci/o/tehnicki-podaci), [obavijest o aplikacijskom certifikatu](https://porezna.gov.hr/fiskalizacija/gotovinski-racuni/gotovinski-racuni-novosti/o/obavijest-obveznicima-fiskalizacije-istek-aplikacijskog-certifikata).


### Službeni F1.0 WSDL/XSD v1.10

Izvor: [Porezna uprava – tehnički podaci](https://porezna.gov.hr/fiskalizacija/gotovinski-racuni/tehnicki-podaci/o/tehnicki-podaci). Kontrolne zbrojeve iz dostavljenih originalnih EDUC/PROD ZIP-ova sadrži `resources/f1/v1.10/manifest.json`.

```bash
python3 scripts/import_f1_contracts.py --source /putanja/do/izvornih-zipova
python3 scripts/import_f1_contracts.py --verify
```

Uvezene datoteke moraju biti prisutne u distribuciji biblioteke. Stvarni SOAP transport odbija slanje ako nedostaju ili ako je izmijenjena XSD shema. XSD validacija provodi se prije slanja i nakon HTTP 200 odgovora, prije povrata rezultata. Službeni paketi su uključeni u repozitorij; CI provjerava njihove izvorne bajtove bez mrežnog dohvata. Nepodudarnost SHA-256 zaustavlja provjeru. Dodatno su potrebni stvarni EDUC testovi.

**Važno:** oba dostavljena WSDL-a imaju testnu adresu u `soap:address`. PROD WSDL ima devet operacija, EDUC deset (uključujući provjeru). WSDL se ne koristi za automatski odabir mrežnog endpointa. F1 transport zadržava postojeće eksplicitne EDUC/PROD adrese. Javni API nudi `submitXml(string $xml): ResponseParser` za XML operacije iz v1.10 ugovora, uključujući promjenu podataka računa i radno vrijeme. Modeli visoke razine za nove operacije i stvarna EDUC interoperabilnost još nisu potvrđeni. Oba WSDL-a objavljuju isti SOAPAction za `prijaviRadnoVrijeme` i `promijeniPodatkeRacuna`; prijava radnog vremena blokirana je u PROD do službene potvrde. Operacija `provjera` dopuštena je samo u EDUC. Ovo nije F2.0 UBL/CIUS paket.

## Integracijski API

`submitXml()` prihvaća XML dokument zahtjeva, validira ga prema službenoj XSD, dodaje SOAP omotnicu, potpisuje ne-Echo zahtjeve i koristi isključivo konfigurirani službeni CIS endpoint. `signAndSend()` koristi isti tok nakon serijalizacije PHP modela. Nisu potrebni korisnički portal, web sučelje ili baza podataka za pozivanje biblioteke.

### Sigurno potpisivanje zahtjeva

F1 potpis generira se unutar konačne SOAP omotnice s ispravnim XMLDSig namespaceom, RSA-SHA256 i ekskluzivnom kanonikalizacijom. Prije slanja provjerava se potpis nakon serijalizacije te službena XSD. Klijentski PKCS#12 učitava se isključivo iz čitljive lokalne datoteke (najviše 4 MiB), uz provjeru podudarnosti privatnog ključa, RSA najmanje 2048 bita i vremenske valjanosti. Neuspjela zamjena certifikata ne mijenja prethodnu konfiguraciju. Ne prihvaćaju se već potpisani zahtjevi, neispravni ili duplicirani identifikatori ni DTD. Ovaj F1 XMLDSig profil nije XAdES-B; opoziv certifikata i EDUC interoperabilnost ostaju zasebni uvjeti prihvatljivosti.

## F2.0 — lokalna strukturna validacija

U repozitoriju su četiri originalna službena paketa i 25 XML ugovora (WSDL, XSD i Schematron). Izvori: [Fiskalizacija 2.0](https://porezna.gov.hr/fiskalizacija/bezgotovinski-racuni/fiskalizacija-bezgotovinskih-racuna) i [eRačun](https://porezna.gov.hr/fiskalizacija/bezgotovinski-racuni/eracun). Integritet se provjerava pomoću `python3 scripts/import_f2_contracts.py --verify`. Oba F2 servisna XSD-a uvoze XMLDSig shemu koju njihovi ZIP-ovi ne sadrže; validator koristi zasebno verificiranu standardnu XMLDSig shemu iz F1 paketa u privremenom lokalnom direktoriju, bez izmjene izvornog ugovora.

```php
use Brendigo\Fiskalizacija\F2SchemaValidator;
F2SchemaValidator::validateUbl($invoiceOrCreditNoteXml);
F2SchemaValidator::validateFiscalSoap($soapXml);
```

Ove metode obavljaju isključivo strukturnu XSD validaciju. Ne dokazuju HR CIUS/EXT poslovnu sukladnost, kriptografsku ispravnost potpisa, opoziv certifikata niti prihvat od Porezne uprave. Službena HR CIUS/EXT pravila izvršavaju se lokalnim XSLT2 procesorom. Zaseban F2 SOAP klijent podržava pripremu i prijenos izvornih XML zahtjeva, ali nije još potvrđen u EDUC okruženju. Nema slanja podataka tijekom lokalnih testova.

### HR CIUS/EXT lokalna validacija

Instalirajte Java i Saxon HE (npr. Debian/Ubuntu: `default-jre-headless libsaxonhe-java`). Putanje su lokalna konfiguracija operatora, ne korisnički unos. Nije potreban mrežni servis. API prvo provjerava UBL XSD, zatim kompilira izvorni hrvatski Schematron s uključenim šifrarnikom i izvršava ga preko ISO SVRL compilera.

```php
$validator = new \Brendigo\Fiskalizacija\HrSchematronValidator('/usr/bin/java', '/usr/share/java/Saxon-HE.jar');
$errors = $validator->violations($xml); // id, flag, location, message
$validator->validate($xml); // iznimka kod neispravnog dokumenta
```

Ovo je izvršavanje dostavljenog hrvatskog Schematrona, ne potvrda svih EN16931 poslovnih pravila, potpisa ili stvarnog prihvata eRačuna. Nedostupan runtime ili neuspjelo izvršavanje rezultira iznimkom, ne prolazom. Izvor i licenca ISO compilera nalaze se u resources/schematron.

## F2.0 — potpisivanje, transport i eIzvještavanje

- [UBL generator i ograničeni porezni profil](docs/ubl-api.md)
- [F2 XAdES, SOAP i eIzvještavanje API](docs/f2-xades-api.md)
- [Mapiranje UBL-a u ulazne i izlazne F2 zahtjeve i isporuke bez eRačuna](docs/ubl-fiscalization-api.md)
- [Šifrirani transakcijski F2 dnevnik, offline migracija, rotacija ključa i oporavak](docs/f2-transaction-journal.md)

Za integraciju se koriste `F2SoapClient::prepare()`, `F2SoapClient::sendPrepared()` i `F2ReportingBuilder`. Ne trebaju korisnički račun, web sučelje ili baza podataka unutar biblioteke. Mrežno slanje zahtijeva privatni trajni direktorij i 32-bajtni slučajni ključ za `F2ReplayJournal`, koji rezervira identifikatore zahtjeva i odgovora. Dnevnik trajno pohranjuje AES-256-GCM šifrirani zahtjev, primljeni kandidat i lokalni rezultat. Pozivajuća aplikacija odgovorna je za zaštitu, backup i razrješenje nepoznatog ishoda. Nema automatskog ponavljanja fiskalnih zahtjeva. Ne uključujte PROD prije stvarne EDUC provjere, provjere opoziva i potpune interoperabilnosti potpisa. `UblFiscalizationMapper` priprema ulazne i izlazne fiskalizacijske poruke za ograničeni domaći EUR profil. Ostali porezni profili, AMS/MPS i stvarni EDUC prihvat ostaju nezavršeni.

## AMS/MPS i PKI

- [AMS DNS discovery i MPS kandidati](docs/ams-mps-api.md)
- [Lokalna CRL provjera opoziva](docs/certificate-revocation-api.md)

Potpisano F1/F2 mrežno slanje zahtijeva aktualnu OCSP/CRL politiku za CIS i klijentske certifikate. Dostupna je lokalna OCSP DER provjera i ograničena SHA-256 autentifikacija MPS metapodataka. Dostupan je HTTPS OCSP s nonceom i CRL spremište s monotonom provjerom i atomarnim osvježavanjem na poziv. Periodični scheduler ima CLI ulaz za cron; stvarni mrežni prihvat PKI servisa, EV provjera i stvarna MPS interoperabilnost ostaju otvoreni.

Potpisani mrežni F1/F2 zahtjevi zahtijevaju `LivePkiPolicy` za klijentske i CIS certifikate. Statična CRL politika više nije dovoljna. `PkiRefreshScheduler::tick()` koristi potpisani nextUpdate; poziv se konfigurira u cron/systemd timeru integratora. Offline validacija ostaje dostupna; F1 Echo zahtijeva strogu TLS politiku. Vidi [PKI konfiguraciju](docs/certificate-revocation-api.md).

Opcionalna neovisna CRL kontrolna pohrana i vanjsko monotoničko PKI sidro te obvezna mrežna TLS politika (CRL cijelog lanca, obvezni OCSP stapling) dostupne su u [PKI dokumentaciji](docs/certificate-revocation-api.md). Potpuna interoperabilnost sa službenim serverima, EV i stvarni EDUC prihvat nisu potvrđeni.

Za F1/F2/MPS mrežne pozive obvezno konfigurirajte `TlsRevocationPolicy`, uključujući Echo. Bez nje se mrežni poziv ne izvršava. Stvarni EDUC prihvat nije potvrđen.

Vanjsko PKI sidro zahtijeva zaseban pouzdani host i inicijalizaciju, autorizirani transport te neovisno pohranjen potpisni ključ. Vidi [PKI dokumentaciju](docs/certificate-revocation-api.md). Lokalni testovi nisu potvrda izdvojenog produkcijskog autoriteta.

### Zaštitni kod izdavatelja (ZKI)

`F1Zki::generate()` i metode `generirajZastKod()` odabiru algoritam po datumu izdavanja računa: RSA-SHA1 do 31.12.2026. prema čl. 16 NN 153/2025, RSA-SHA256 od 1.1.2027. prema čl. 5 i 13 NN 97/2026 i tehničkoj specifikaciji v2.7, poglavlje 12. MD5 nad binarnim potpisom ostaje 32-znakovni ZKI. XMLDSig zahtjeva i dalje koristi RSA-SHA256; to nije algoritam ZKI-ja. Datum u potpisu koristi razmak, a iznos egzaktni decimalni tekst. `reconstructHistoricalSha1()` zadržava eksplicitnu rekonstrukciju starog profila. Ne preračunavajte ranije izdane ZKI-jeve pri naknadnoj dostavi ili promjeni načina plaćanja; čuvajte izvorne vrijednosti. Stvarni EDUC prihvat nije potvrđen.

### Egzaktni novčani iznosi u F1 modelima

Modeli `RacunType`, `RacunNapojnicaType`, `RacunPNPType`, `RacunPDType`, `PorezType`, `PorezOstaloType`, `NaknadaType` i `NapojnicaType` prihvaćaju novčana polja kao decimalni tekst s točkom (najviše dvije decimale) ili cijeli broj. `F1Decimal` normalizira tekst bez pretvorbe u float: iznosi najviše 15, stope najviše tri cijele znamenke, dvije decimalne znamenke prema lokalnom XSD v1.10. Znak plus i vodeće nule normaliziraju se, negativna nula postaje `0.00`. Opcionalni iznosi oslobođenja, marže i neoporezivog dijela mogu se ukloniti s `null`. Float, eksponent, razdjelnik tisućica i višak decimala sada se odbijaju umjesto tihog zaokruživanja. To je namjerna nekompatibilnost za stare pozivatelje: koristite npr. `setIznosUkupno('125.00')`, a ne `125.0`. Ne mijenjajte iznose ni ZKI ranije izdanih računa; migrirajte pozivatelje na izvorne decimalne vrijednosti. Ova provjera nije obračun poreza, niti pokriva sve F1 poslovne operacije.

### QR kod za F1 račun

`new QRGenerator($jirIliZki, $datumIzdavanja, '125.00')` generira lokalni URL i PNG bez mrežnog slanja. Prihvaća JIR ili originalni ZKI, stvaran kalendarski datum te egzaktni iznos. Parametar `izn` sadrži cente bez separatora i vodećih nula; najviše 10 znakova uključujući minus (strože od XSD iznosa). PNG koristi ECC L i bijelu marginu. Integrator mora otisnuti simbol najmanje 20 × 20 mm uz najmanje 2 mm praznog prostora sa svih strana, bez logotipa. ISO/IEC 15415 kvaliteta stvarnog otiska i službeni prihvat nisu potvrđeni. Za ranije račune koristite originalne iznose u njihovoj tadašnjoj valuti; nema konverzije. Izvor: https://porezna.gov.hr/fiskalizacija/gotovinski-racuni/tehnicki-podaci/o/tehnicki-podaci (v2.7, odjeljak 2.7).

### Stroga lokalna provjera novog običnog F1 računa

`$api->validateNewInvoiceXml($xml)` provjerava XSD, egzaktne iznose u centima, zbroj osnovica PDV-a, PDV-a, iznosa oslobođenja, neoporezivih iznosa i naknada, te ZKI iz istog XML-a s trenutačnim klijentskim ključem. `$api->submitNewInvoiceXml($xml)` provodi istu provjeru prije redovnog sigurnog SOAP toka. Ovo je eksplicitni ograničeni profil novog običnog računa (64-bitni PHP, stope 5/13/25, PDV zaokružen na razini dostavljene osnovice, bez marže, PNP-a, ostalih poreza i paragon računa). Strogo se odbijaju nepodržani profili i razlike od jednog centa; zbirno zaokruživanje po stavkama može zahtijevati zasebnu provjeru. Nije univerzalna zakonska formula ni zamjena za knjigovodstveni obračun. Za naknadnu dostavu, posebne profile i povijesne račune zadržava se postojeći `submitXml()` tok bez preračunavanja povijesnog ZKI-ja. Ne generira se novi ZKI tijekom validacije. Izvor strukture i pravila OIB primatelja: tehnička specifikacija F1 v2.7, odjeljak 2.1, str. 15–18. Službeni EDUC prihvat nije potvrđen.
