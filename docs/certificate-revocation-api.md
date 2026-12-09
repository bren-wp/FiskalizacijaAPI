# Provjera opoziva certifikata (CRL)

`CertificateRevocationPolicy($opensslPath,$trustedRootsPem,$crlsPem,$intermediatesPem)` koristi lokalni OpenSSL 3, izričite trust anchor certifikate, posredničke certifikate i potpisane CRL liste. Ne koristi sistemske trust anchor certifikate ni mrežni download. `assertValid($leafPem)` zahtijeva valjani lanac, aktualne CRL liste i sigurnosnu razinu 2. OpenSSL provjerava potpis i valjanost CRL-a te opoziv kroz lanac. Nema soft-fail prihvata. CRL paketi su pouzdana konfiguracija operatora, ne proizvoljan korisnički unos. Operator mora redovito pribavljati aktualne službene CRL liste; objekt sadrži snapshot i treba ga rekonstruirati nakon osvježavanja. Za dohvat i zaštitu od vraćanja starije CRL liste postoji zasebni CrlRefreshStore; za OCSP postoji OcspResponseVerifier. Delta CRL, scheduler i integracija OCSP-a u sve transporte još nisu dovršeni. Stvarni CIS lanci nisu verificirani.

`new FiscalResponsePolicy($cisCertificates,$cisCrlPolicy)` filtrira certifikate koji nisu prošli provjeru. F2 `sendPrepared()` obvezno zahtijeva obje politike, CIS i klijentsku (peti argument konstruktora `F2SoapClient`). Offline provjera i F1 postojeći API ostaju kompatibilni; F1 offline provjera ostaje dostupna; za potpisano mrežno slanje sada je obvezna LivePkiPolicy. Prije produkcije potrebni su stvarni EDUC testovi. Lokalni testovi koriste zasebnu privremenu CA, stvarne potpise CRL-a, opozvani i neopozvani certifikat te istekle liste. Nema stvarnih privatnih ključeva u repozitoriju.

Referenca: https://docs.openssl.org/3.0/man1/openssl-verification-options/ i https://docs.openssl.org/3.0/man1/openssl-verify/.

## OCSP DER provjera

`OcspResponseVerifier($opensslPath,$chainPolicy,$trustedRootsPem)->assertGood($leafPem,$issuerPem,$responseDer)` provjerava prethodno pribavljen DER odgovor pomoću OpenSSL-a, s neovisno konfiguriranim korijenima povjerenja i postojećom CRL provjerom lanca. Zahtijeva odgovarajući certifikat, provjeren potpis odgovora, status good, thisUpdate unutar jednog sata (60 sekundi tolerancije budućeg vremena) i obvezan neistekli nextUpdate. Odbija upozorenja, nepoznati status, pogrešan certifikat i nevaljan odgovor. Ovo je lokalna provjera snapshot odgovora bez nonce korelacije; za mrežni dohvat s nonceom postoji checkOnline(), a za CRL osvježavanje i anti-rollback postoji CrlRefreshStore. Za mrežno slanje F1/F2 obvezna je LivePkiPolicy s nonce-bound OCSP provjerom. Prije produkcije potrebna je stvarna provjera službenih izdavatelja i njihovih odgovora. Referenca: https://docs.openssl.org/3.1/man1/openssl-ocsp/.

## OCSP mrežni transport s nonceom

`OcspResponseVerifier::checkOnline($leafPem,$issuerPem,new ApprovedPkiEndpoint($approvedHttpsUrl,$approvedPublicIpv4))` generira nonce pomoću OpenSSL-a, šalje DER POST (application/ocsp-request), provjerava točan nonce iz poslanog zahtjeva te zasebno potpis, identitet, status i svježinu. URL i IP moraju biti neovisno konfigurirani; HTTP, preusmjeravanja, proxyji i privatne adrese nisu dopušteni. Responder koji ne vraća nonce odbija se, čak i kad OpenSSL vraća uspješan izlazni status uz upozorenje. Lokalne kriptografske testove odvojiti od stvarnog mrežnog prihvata; HTTP-only službeni responderi nisu podržani. Mrežni F1/F2 zahtjevi (osim Echo dijagnostike) zahtijevaju LivePkiPolicy.

## Trajno CRL spremište i osvježavanje

`CrlRefreshStore($privateDirectory,$opensslPath,$issuerPem)` koristi jednu neovisno konfiguriranu CA i jedan CRL distribucijski izvor po direktoriju (0700). `refresh(new ApprovedPkiEndpoint($approvedHttpsUrl,$approvedPublicIpv4))` preuzima DER listu, provjerava potpis, redni broj (do 20 bajtova), vremensku valjanost i kanonski DER. `accept($der)` omogućuje siguran lokalni unos. `currentPem()` ponovno autentificira trenutnu listu i odbija istek; rezultat se koristi za konstrukciju CertificateRevocationPolicy. Pozivatelj periodično poziva refresh te rekonstruira politike iz currentPem() prije slanja. Zaštita od rollbacka uspoređuje trajno pohranjenu listu pod lokalnim lockom, čak i ako je istekla, odbija niži broj, stariji thisUpdate i konflikt istog broja; zatim zapisuje datoteku uz fsync i atomarnu zamjenu. Ne brišite current.der niti vraćajte stari backup. Ne štiti od napadača koji može vratiti cijelo spremište. Nema automatskog raspoređivača, provjere delta/indirect CRL profila, fizičkog power-loss dokaza, niti automatskog dohvaćanja AIA/CDP URL-ova; za svaki izvor operator mora potvrditi da je ista potpuna CRL distribucijska točka. HTTP-only izvori nisu podržani. Lokalna provjera lanca i dalje ostaje obvezna.

## Obvezna mrežna PKI politika

`LivePkiPolicy($opensslPath,$rootsPem,[$store1,$store2],$responders,$intermediatesPem)` povezuje aktualne CRL liste i OCSP s nonceom. `$responders` je mapa SHA-256 otiska certifikata na `['issuer'=>$issuerPem,'endpoint'=>$approvedPkiEndpoint]`. Nema automatskog povjerenja u AIA/CDP URL. Za potpisane F1 zahtjeve konfigurirajte `Fiskalizacija::setTrustedCisCertificates($cisCerts,$cisLivePki)` i `setClientPkiPolicy($clientLivePki)`. Low-level SoapClient zahtijeva setResponsePolicy i setClientPki; provjerava potpis i identitet certifikata iz zahtjeva. F1 Echo je nepotpisana dijagnostika i zadržava TLS provjeru. F2: `new F2SoapClient(new FiscalResponsePolicy($cisCerts,null,$cisLivePki),'EDUC',false,$journal,null,$clientLivePki)`. Bez potpune politike potpisani zahtjevi ne mogu krenuti prema CIS-u. Pri autentifikaciji odgovora ponavlja se provjera konfiguriranih CIS certifikata; trošak mrežnih provjera i dostupnost respondera ostaju produkcijski rizici. Lokalna offline provjera bez mrežnog slanja i dalje je dostupna. Mrežna OCSP provjera obuhvaća konfigurirane leaf certifikate; CRL provjera obuhvaća lanac. Nema automatskog OCSP za sve posrednike niti TLS server certifikate.

## Periodična CRL provjera

`PkiRefreshScheduler(['issuer-a'=>['store'=>$store,'endpoint'=>$approvedEndpoint]],3600)->tick()` izvršava jedan prolaz. Pozivajte ga iz cron/systemd timera, npr. svake 5 minuta, i alarmirajte svaki `failed` status. Nema vlastitog procesa u pozadini. Raspored se rekonstruira iz potpisanog nextUpdate trajne liste. Ako osvježavanje ne uspije, postojeća lista nije izbrisana; nakon isteka LivePkiPolicy blokira slanje. Nema automatskog ponavljanja fiskalnih zahtjeva. Zaštita od vraćanja cijelog spremišta, stvarni mrežni PKI prihvat i fizički power-loss nisu potvrđeni.

### CLI i cron

Pouzdana lokalna PHP konfiguracija mora učitati Composer autoloader aplikacije i vratiti PkiRefreshScheduler objekt. Ne prihvaćati konfiguraciju iz HTTP zahtjeva niti iz direktorija dostupnog za upis nepouzdanim korisnicima. Primjer periodičnog poziva (putanje prilagoditi instalaciji):

```cron
*/5 * * * * /usr/bin/php /opt/fiskalizacija/scripts/pki-refresh.php /etc/brendigo/pki-config.php
```

CLI vraća JSON status po izvoru, izlazni status 0 kad su svi izvori aktualni ili osvježeni, 1 kod neuspjeha i 2 kod pogrešne putanje konfiguracije. Operator mora instalirati i nadzirati cron; knjižnica ga ne mijenja automatski. CLI ne šalje fiskalizacijske zahtjeve. Trenutačno ne postoji obvezna provjera OCSP-a TLS peer certifikata ili svih posrednika; CRL lanac i nonce-bound OCSP aplikacijskog leaf certifikata čine zasebnu sigurnosnu politiku.
