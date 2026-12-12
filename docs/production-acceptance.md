# Produkcijske blokade i sigurnosna verifikacija

Ovaj zapis dokumentira ograničenu reviziju sigurnosnih granica AMS, PKI i transakcijskog dnevnika, ne potpuni audit.

| Područje | Nalaz / kriterij prihvata |
|---|---|
| AMS | DNS NAPTR daje kandidata; sistemski resolver nije dokaz DNSSEC-a. Zabraniti automatsko usmjeravanje računa prije autentifikacije MPS-a i odredišta. |
| MPS | Potreban zaseban verifikator službenog profila, validacija identiteta sudionika i dokumenta, politika TLS/EV, zaštita od SSRF-a i provjera stvarne interoperabilnosti. |
| PKI | Lokalna provjera CRL lanca obvezna u F2 mrežnom transportu. Preostaju automatsko osvježavanje, anti-rollback CRL, OCSP, stvarni CIS i klijentski lanci, F1 obvezna provjera. |
| Dnevnik | AES-GCM i fsync, offline rotacija; zadržati sve radnike zaustavljene pri migraciji. Brisanje ili vraćanje cijelog dnevnika ne detektira se pouzdano. |
| XAdES | Ograničeni RSA profil; potrebna neovisna ETSI interoperabilnost i provjera stvarnog CIS odgovora. |
| PDV | Ograničeni domaći EUR/S/Z/E/AE profil s prilagodbama; O je UBL-only i nije dopušten u F2 mapperu. K/G, posebni HR režimi, puna EN16931 sukladnost i stvarni EDUC prihvat nisu potvrđeni. |

## Fizički power-loss prihvat

Na zasebnom testnom računalu i isključivo sa sintetičkim podacima, dokumentirati datotečni sustav, uređaj, cache/barijere i verziju PHP-a. Prekinuti fizičko napajanje nakon rezervacije, zapisa zahtjeva, odgovora, prije i poslije objave rezultata, te tijekom migracije i nakon objave dovršetka. Nakon ponovnog pokretanja provjeriti byte-identičan oporavak svih potvrđenih zapisa, očuvanje rezervacija, fail-closed oštećenja, nepoznati ishod za nepotvrđene faze i zabranu automatskog ponavljanja. Ponoviti za svaku podržanu konfiguraciju; pohraniti stvarne dokaze i rezultate. Testovi prisilnog prekida procesa i rekonstruirane nedovršene migracije nisu fizički power-loss testovi. Ovaj protokol nije izvršen u ovom ciklusu.

Stabilno izdanje zahtijeva još stvarni ovlašteni EDUC prihvat, punu poreznu pokrivenost, sveobuhvatni sigurnosni/backdoor/dead-code/semantic-clone audit i uspješan CI na točnom release commitu.

## Dodatna PKI verifikacija

OCSP HTTPS transport s nonceom i CRL refresh/anti-rollback spremište dostupni su kao eksplicitne metode. Ne predstavljaju potvrđen automatski produkcijski ciklus; integrator mora konfigurirati službene HTTPS izvore i periodično osvježavanje. MPS mrežni klijent zahtijeva neovisnu AS4 CRL politiku. EV TLS, potpuna AS4 interoperabilnost, potpuni audit, stvarni EDUC i fizički power-loss prihvat ostaju blokade.

## Obvezna online PKI politika

F1/F2 potpisano mrežno slanje sada zahtijeva aktualni CRL lanac i OCSP s nonceom za konfigurirane aplikacijske certifikate. F1 Echo ostaje TLS dijagnostika. CLI scheduler izvršava periodični prolaz iz vanjskog cron timera; ne šalje račune. Stvarni službeni PKI responderi, TLS peer revokacija, OCSP posrednika, EV/AS4 interoperabilnost, fizički power-loss i stvarni EDUC još nisu verificirani. Ograničenja vremena odziva i dostupnosti respondera mogu blokirati legitimne zahtjeve; ne koristiti PROD prije potvrde interoperabilnosti. Zaštita od vraćanja cijelog CRL spremišta nije dovršena.

Neovisna kontrolna CRL pohrana detektira rollback cachea, uz zaseban backup lifecycle. Istodobni rollback oba direktorija detektira se samo uz konfigurirano neovisno vanjsko sidro. Obvezna stroga TLS politika provjerava CRL cijelog lanca i stapled OCSP u handshaku za F1/F2/MPS. Službeni serveri i EV svojstvo nisu verificirani, stoga se ne označava potpun TLS/AS4 prihvat.

Vanjski monotonički PKI protokol i referentni CLI autoritet dostupni su; lokalni procesni testovi ne zamjenjuju izdvojeni produkcijski host. F1/F2/MPS sada zahtijevaju TLS opoziv tijekom handshaka. EV TLS, potpuna AS4 razmjena, porezni/UBL profili, eReporting, ETSI, stvarni EDUC, fizički power-loss i potpuni audit ostaju blokade. Službeni responderi bez staplinga bit će blokirani; nije dokazana njihova kompatibilnost. Ne objavljivati stabilno izdanje prije verifikacije.

O identitet: pregledana tehnička specifikacija Porezne uprave, dokument 222, odjeljci 3.1.3.10–11. Alternativa izdavatelja kod O dokumentnog troška postoji; primatelj i eIzvještavanje nisu potvrđeni. O/HR:O prilagodbe ostaju UBL-only. Izvor: https://porezna.gov.hr/fiskalizacija/api/dokumenti/222.

K/G: uvedeni ograničeni UBL profili HR→SI i HR→CH, bez F2 aktivacije; još potrebni drugi nacionalni identiteti, vanjska provjera registracije, dokazi isporuke, prilagodbe i službena semantika F2 identifikacije. O F2 blokada ostaje.

K/G dopuna: K podržava SI/AT/DE, G CH; fiksne i postotne UBL prilagodbe implementirane. Izvanmrežne kontrolne znamenke ne zamjenjuju VIES, dokaz isporuke ni službenu F2 semantiku. Nova verifikacija ovisi o CI-ju.

VIES: sintaktički katalog 27 EU + XI prefiksa i eksplicitni HTTPS checkVat klijent implementirani; lokalni parser testovi ne dokazuju stvarnu registraciju niti interoperabilnost. Službeni WSDL nije preuzet, stvarna autorizirana provjera i checkVatApprox potvrda konzultacije preostaju. K UBL podržane države ostaju AT/DE/SI. O/K/G F2 blokada ostaje.

VIES nastavak: proširena lokalna kontrolna znamenka za 10 K država i ograničeni checkVatApprox s identifikatorom konzultacije. Službeni WSDL i ovlaštena live interoperabilnost ostaju blokade; nema automatskog F2 slanja. Potpuna nacionalna pokrivenost i svi posebni režimi ostaju nepotvrđeni.

VAT nastavak: 16 stranih K odredišta (dodani GR/HU/IT/LT/SE/SK) i zasebna lokalna HR provjera, zajednički OIB checksum prije UBL generiranja, F2 mapiranja i eIzvještavanja. Čeka novi CI. Preostali nacionalni algoritmi i posebne varijante, službeni VIES WSDL/live provjera, O/K/G F2 mapiranje, posebni HR režimi i EDUC ostaju blokade.

## Potpuni izvanmrežni PHPUnit ciklus

Četiri zastarjela testa prebačena su na lokalno generirane testne ključeve i sintetičke odgovore. CI pokreće cijeli `phpunit.xml` suite nakon instalacije Java/Saxon runtimea, uz neuspjeh na warning/risky testovima. Testovi obuhvaćaju F1 javni API, ZKI, PKCS#12, XMLDSig, XSD v1.10, JIR i p002 korelaciju, Echo i stvarni F2 protokol eIzvještavanja. Sintetički JIR i p002 nisu službeni rezultati. Mrežno slanje bez odgovarajuće politike blokirano je; ovlašteni stvarni EDUC prihvat ostaje zaseban obvezni kriterij. Nema tajnih podataka u testovima niti preuzimanja stvarnih računa.

## Prijelaz ZKI 2026/2027 i QR

NN 153/2025, čl. 16 propisuje RSA-SHA1 do kraja 2026.; NN 97/2026 čl. 5 i 13 od 1.1.2027. upućuje na tehničku specifikaciju, v2.7 poglavlje 12 (RSA-SHA256). ZKI profil odabire se po datumu izdavanja; XMLDSig zahtjeva ostaje RSA-SHA256. QR format temelji se na v2.7 odjeljku 2.7 (JIR/ZKI, datum, cijeli centi, 10 znakova s minusom). Izvori: https://narodne-novine.nn.hr/clanci/sluzbeni/2025_12_153_2278.html i https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_97_1181.html. Očuvati originalne povijesne ZKI vrijednosti; lokalni test ne potvrđuje EDUC ni fizičku kvalitetu QR otiska. Novi FINA ECC certifikati ostaju zaseban kriterij interoperabilnosti.

## Ograničeni strogi F1 profil novog računa

`F1InvoiceConsistency` provjerava iznos i ZKI na istom XSD-validiranom dokumentu bez float aritmetike. Eksplicitni profil nije obvezna univerzalna formula CIS-a: marža, PNP, ostali porezi, posebne namjene, naknadna dostava, račun iz knjige računa, zasebno zaokruživanje po stavkama i povijesni certifikati ostaju izvan njegova prihvata. Postojeći transport zadržan je radi očuvanja izvornih podataka i kompatibilnosti. Potpuna verifikacija poreznih profila i EDUC ostaju obvezni.
