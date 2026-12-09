# F2 XAdES API

`F2XadesSigner::sign($requestXml, $privateKey, $certificatePem)` vraća SOAP s kvalificiranim id atributom, RSA-SHA256 i dvije SHA-256 reference (tijelo i SignedProperties). `F2XadesVerifier::verify($soap, $trustedCertificatePem)` provjerava XSD, reference, algoritme, certifikat i potpis. Certifikat se konfigurira neovisno o poruci. Profil je namjerno ograničen na RSA, exclusive C14N, SigningCertificateV2 sa SHA-512. IssuerSerialV2 nije uključen; potpuna ETSI i EDUC interoperabilnost nisu potvrđene. Nema OCSP/CRL provjere, tvrdnje o prihvatu fiskalizacije. Izvor: https://porezna.gov.hr/fiskalizacija/api/dokumenti/222 (v1.17, poglavlje 11). Primjeri dokumentacije s praznim URI nisu prihvaćeni u ovom profilu; zahtijeva se izričita referenca na kvalificirani id.
 
## F2 SOAP transport

`F2SoapClient::prepare()` potpisuje i validira svih pet vrsta XML zahtjeva bez slanja. Pozivatelj mora pohraniti točne bajtove i vlastiti ID prije `sendPrepared()`. Konstruktor koristi EDUC po zadanim postavkama; PROD zahtijeva izričito omogućavanje. TLS, fiksne službene adrese, ograničenje odgovora i provjera XAdES potpisa obvezni su. `idZahtjeva` dodjeljuje CIS pa se ne uspoređuje s lokalnim ID-jem; vezanje je na sinkroni HTTP poziv i očekivanu vrstu odgovora, bez dokaza zaštite od ponovljenog valjanog odgovora. Transport ne ponavlja zahtjev automatski. Stvarna EDUC/PROD interoperabilnost i revokacija nisu potvrđene; ne koristiti u produkciji prije verifikacije. API ne gradi automatski poslovne XML podatke iz UBL-a.

## Strukturirano eIzvještavanje

`F2ReportingBuilder::payments($records,$id,$key,$certificate)`, `rejections(...)` i `authorizations($oib,$id,$key,$certificate)` vraćaju potpisane i XSD-validirane SOAP poruke za ručno upravljanje slanjem. Naplata i odbijanje primaju 1–100 zapisa s nazivima polja službene XSD; iznosi su decimalni nizovi s dvije decimale, OIB se provjerava kontrolnom znamenkom. Ne podržava automatsko mapiranje isporuke bez eRačuna ni punu poslovnu provjeru rokova. Za preostale operacije koristi se priprema izvornog XML-a kroz F2SoapClient. U CI-ju se koriste samo lokalno generirani testni certifikati.

### Primjer pripreme naplate (bez mrežnog slanja)

```php
use Brendigo\Fiskalizacija\F2ReportingBuilder;
use Brendigo\Fiskalizacija\F2SoapClient;
use Brendigo\Fiskalizacija\FiscalResponsePolicy;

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
// $client = new F2SoapClient(new FiscalResponsePolicy([$trustedEducCisPem]), 'EDUC');
// $result = $client->sendPrepared($soap, $clientCertificatePem);
```

Ključevi i certifikati su konfiguracija integratora; ne preuzimaju se iz nepouzdanih zahtjeva. Ne zapisujte privatne ključeve ni lozinke u dnevnik. Dnevnik fiskalnih poruka mora biti zaštićen jer može sadržavati osobne i poslovne podatke. HTTP pogreška ili prekid veze ne dokazuju da CIS nije obradio zahtjev.

Odgovor za evidentiranje sadrži localId (lokalna oznaka), serverRequestId (CIS UUID), accepted (autentificiran poslovni status), errorCode i responseXml. Za ovlaštenja vraća authorizedOibs umjesto statusa evidentiranja. Kriptografska provjera ne potvrđuje neovisno da je odgovor svjež niti da odgovara konkretnom lokalnom identifikatoru. Primjena u produkciji zahtijeva potvrdu tog protokolskog ograničenja i sigurnu politiku ponovljenih odgovora.

### Preostali uvjeti stabilnog izdanja

- ETSI neovisna interoperabilnost XAdES, uključujući dodatne algoritme i profile službenih odgovora.
- Opoziv certifikata, stvarni EDUC prihvat svih pet operacija i F1 prihvat svih operacija.
- Cjelovito UBL mapiranje, ulazni i izlazni računi, posebne porezne kategorije, isporuke bez eRačuna, AMS/MPS.
- Potpuna sigurnosna i produkcijska verifikacija; lokalni testovi nisu zamjena za prihvat Porezne uprave.
