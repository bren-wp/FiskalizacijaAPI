# F2 XAdES API

`F2XadesSigner::sign($requestXml, $privateKey, $certificatePem)` vraća SOAP s kvalificiranim id atributom, RSA-SHA256 i dvije SHA-256 reference (tijelo i SignedProperties). `F2XadesVerifier::verify($soap, $trustedCertificatePem)` provjerava XSD, reference, algoritme, certifikat i potpis. Certifikat se konfigurira neovisno o poruci. Profil je namjerno ograničen na RSA, exclusive C14N, SigningCertificateV2 sa SHA-512. IssuerSerialV2 nije uključen; potpuna ETSI i EDUC interoperabilnost nisu potvrđene. Nema OCSP/CRL provjere, tvrdnje o prihvatu fiskalizacije. Izvor: https://porezna.gov.hr/fiskalizacija/api/dokumenti/222 (v1.17, poglavlje 11). Primjeri dokumentacije s praznim URI nisu prihvaćeni u ovom profilu; zahtijeva se izričita referenca na kvalificirani id.
 
## F2 SOAP transport

`F2SoapClient::prepare()` potpisuje i validira svih pet vrsta XML zahtjeva bez slanja. Pozivatelj mora pohraniti točne bajtove i vlastiti ID prije `sendPrepared()`. Konstruktor koristi EDUC po zadanim postavkama; PROD zahtijeva izričito omogućavanje. TLS, fiksne službene adrese, ograničenje odgovora i provjera XAdES potpisa obvezni su. `idZahtjeva` dodjeljuje CIS pa se ne uspoređuje s lokalnim ID-jem; vezanje je na sinkroni HTTP poziv i očekivanu vrstu odgovora, uz lokalni trajni dnevnik već viđenih identifikatora i provjeru svježine. Prvi viđeni odgovor unutar prozora nije kriptografski vezan uz lokalni ID. Transport ne ponavlja zahtjev automatski. Stvarna EDUC/PROD interoperabilnost i revokacija nisu potvrđene; ne koristiti u produkciji prije verifikacije. Za ograničeni domaći EUR profil dostupno je [UBL mapiranje](ubl-fiscalization-api.md).

## Strukturirano eIzvještavanje

`F2ReportingBuilder::payments($records,$id,$key,$certificate)`, `rejections(...)` i `authorizations($oib,$id,$key,$certificate)` vraćaju potpisane i XSD-validirane SOAP poruke za ručno upravljanje slanjem. Naplata i odbijanje primaju 1–100 zapisa s nazivima polja službene XSD; iznosi su decimalni nizovi s dvije decimale, OIB se provjerava kontrolnom znamenkom. Za ograničeno mapiranje isporuke bez eRačuna koristi se UblFiscalizationMapper::prepareUnissuedSupply(); puna poslovna provjera rokova nije uključena. Za preostale operacije koristi se priprema izvornog XML-a kroz F2SoapClient. U CI-ju se koriste samo lokalno generirani testni certifikati.

### Primjer pripreme naplate (bez mrežnog slanja)

```php
use Brendigo\Fiskalizacija\F2ReportingBuilder;
use Brendigo\Fiskalizacija\F2SoapClient;
use Brendigo\Fiskalizacija\FiscalResponsePolicy;
use Brendigo\Fiskalizacija\F2ReplayJournal;

$soap = F2ReportingBuilder::payments(
    [[
        'brojDokumenta' => $invoiceId,
        'datumIzdavanja' => $issueDate,
        'oibPorezniBrojIzdavatelja' => $supplierOib,
        'oibPorezniBrojPrimatelja' => $customerOib,
        'datumNaplate' => $paidDate,
        'naplaceniIznos' => $paidAmountDecimal,
        'nacinPlacanja' => 'T',
    ]],
    $uniqueLocalId,
    $clientPrivateKey,
    $clientCertificatePem
);

// Pohranite točan SOAP i lokalni identifikator u trajni dnevnik.
// Tek nakon toga i uz ovlašteni DEMO certifikat:
// $journal = new F2ReplayJournal($privatePersistentDirectory, $journalKeyBytes);
// $client = new F2SoapClient(new FiscalResponsePolicy([$trustedEducCisPem], null, $cisLivePki), 'EDUC', false, $journal, null, $clientLivePki, $tlsPolicy);
// $result = $client->sendPrepared($soap, $clientCertificatePem);
```

Ključevi i certifikati su konfiguracija integratora; ne preuzimaju se iz nepouzdanih zahtjeva. Ne zapisujte privatne ključeve ni lozinke u dnevnik. Dnevnik fiskalnih poruka mora biti zaštićen jer može sadržavati osobne i poslovne podatke. HTTP pogreška ili prekid veze ne dokazuju da CIS nije obradio zahtjev.

Odgovor za evidentiranje sadrži localId (lokalna oznaka), serverRequestId (CIS UUID), accepted (autentificiran poslovni status), errorCode i responseXml. Za ovlaštenja vraća authorizedOibs umjesto statusa evidentiranja. Kriptografska provjera sama ne potvrđuje da je odgovor svjež niti da odgovara konkretnom lokalnom identifikatoru; mrežni klijent dodatno provjerava lokalni vremenski prozor i dnevnik. Primjena u produkciji zahtijeva potvrdu tog protokolskog ograničenja i sigurnu politiku ponovljenih odgovora.

### Preostali uvjeti stabilnog izdanja

- ETSI neovisna interoperabilnost XAdES, uključujući dodatne algoritme i profile službenih odgovora.
- Opoziv certifikata, stvarni EDUC prihvat svih pet operacija i F1 prihvat svih operacija.
- Cjelovito UBL mapiranje, ulazni i izlazni računi, posebne porezne kategorije, isporuke bez eRačuna, AMS/MPS.
- Potpuna sigurnosna i produkcijska verifikacija; lokalni testovi nisu zamjena za prihvat Porezne uprave.

## Trajne oznake pokušaja i odgovora

Za sendPrepared() obvezan je F2ReplayJournal, četvrti argument konstruktora F2SoapClient. Operator stvara privatan lokalni trajni direktorij (0700), izvan web root-a, i konfigurira stabilan 32-bajtni slučajni ključ; isti direktorij moraju koristiti svi procesi istog integratora. Atomska rezervacija direktorija po SHA-256 identifikatoru blokira ponovljeno slanje lokalnog ID-a i već viđene autentificirane odgovore/CIS UUID. Oznake ostaju i nakon prekida ili pada procesa. Ne brišu se automatski. Lokalni prozor svježine odgovora je ±5 minuta po Europe/Zagreb vremenu; prijelaz ljetnog vremena može izazvati sigurno odbijanje. Dnevnik sada pohranjuje sadržaj zahtjeva i odgovora s AES-256-GCM autentificiranim šifriranjem, fsync sinkronizacijom i nepromjenjivim zapisima; vidi [transakcijski dnevnik](f2-transaction-journal.md). Testovi nestanka napajanja i distribuirano zaključavanje nisu potvrđeni. Nema kriptografske korelacije s lokalnim ID-em. Pozivatelj mora razriješiti nepoznati ishod. authenticateResponse() bez dnevnika ostaje samo offline provjera, ne zaštita od ponavljanja. Mrežno slanje bez dnevnika je blokirano.

Za mrežno slanje obvezna je [lokalna CRL politika](certificate-revocation-api.md) za CIS i klijentski certifikat. OCSP, automatizirano osvježavanje i stvarni EDUC prihvat nisu potvrđeni.

Od ovog ciklusa samo statična CRL politika nije dovoljna za mrežno slanje. Konfigurirajte [LivePkiPolicy i periodično osvježavanje](certificate-revocation-api.md) za klijentske i CIS certifikate. Stvarni mrežni PKI/EDUC prihvat nije potvrđen.

TLS politika opoziva obvezna je kao sedmi argument mrežnog F2 klijenta. Offline priprema i verifikacija ne zahtijevaju mrežni TLS.


### Lokalna validacija eIzvještavanja prije potpisa

Strukturirani builder provjerava cijeli paket prije izrade XML čvorova i potpisa: ispravan UTF-8 i dopuštene XML 1.0 znakove, kalendarski valjan datum u formatu YYYY-MM-DD, datum izdavanja od 2026-01-01 do 2100-01-01 te gornju granicu 2100-01-01 za naplatu i odbijanje. Prema lokalno pohranjenoj eIzvjestavanjeSchema.xsd, šifre načina plaćanja su T/O/Z, a vrste razloga odbijanja N/U/O. Broj dokumenta ograničen je na 100 Unicode znakova, razlog odbijanja na 1024; OIB kontrolna znamenka i postojeći nenegativni decimalni profil ostaju obvezni. Konačna XSD i XAdES provjera ostaje obvezna. Ne uvodi se nova pretpostavka o poslovnim rokovima, kronologiji događaja ni pravnoj dopuštenosti pojedine transakcije. Potvrda stvarnog EDUC prihvata ostaje zaseban uvjet.
