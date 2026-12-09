# Matrica usklađenosti – 9. prosinca 2026.

Ovo je razvojna matrica, ne potvrda sukladnosti. Naslijeđeni WSDL v1.7 i dokumentacija v2.5 služe samo za povijesnu referencu.

| Područje | Status / kriterij prihvata |
|---|---|
| F1.0 – krajnja potrošnja | Naslijeđeni SOAP, ZKI, JIR i QR; potrebno potvrditi aktualne WSDL/XSD, potpis i odgovore u EDUC. |
| F1.0 – 2026/2027 | Provjeriti transakcijski račun, OIB primatelja kada je primjenjiv, certifikate, TLS i naknadnu dostavu. |
| F2.0 – eRačun | Nije implementiran cjelovit protokol; potreban UBL 2.1 / HR CIUS, XSD/Schematron, XAdES, razmjena, fiskalizacija izdavanja i zaprimanja, AMS/MPS i eIzvještavanje. |
| Otpornost | Potrebni trajni red zahtjeva, idempotentnost, korelacija odgovora, ponovna dostava i revizijski trag. |
| Produkcija | Zabranjeno označiti stabilnim prije integracijskih i sigurnosnih testova. |

## Službeni izvori

- [Zakon o fiskalizaciji, NN 89/2025](https://narodne-novine.nn.hr/clanci/sluzbeni/2025_06_89_1233.html)
- [Pravilnik o fiskalizaciji računa u krajnjoj potrošnji, NN 153/2025](https://narodne-novine.nn.hr/clanci/sluzbeni/2025_12_153_2278.html)
- [Izmjene pravilnika, NN 97/2026](https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_97_1181.html)
- [Pravilnik o eRačunu, NN 11/2026](https://narodne-novine.nn.hr/clanci/sluzbeni/2026_01_11_88.html)
- [Aktualna dokumentacija F1.0](https://porezna.gov.hr/fiskalizacija/gotovinski-racuni/tehnicki-podaci/o/tehnicki-podaci)
- [Aktualna dokumentacija F2.0](https://porezna.gov.hr/fiskalizacija/bezgotovinski-racuni/fiskalizacija-bezgotovinskih-racuna)

Od 1.1.2027. širi se obveza izdavanja eRačuna na obveznike izvan PDV-a prema zakonskom obuhvatu. Provjeriti primjenjivost po poreznom obvezniku.

## Potvrđene aktualne referentne verzije (9.12.2026.)

- F1.0: tehnička specifikacija v2.7 (21.7.2026.), WSDL EDUC i PROD v1.10 (24.11.2025.). Izvor: [Tehnički podaci Porezne uprave](https://porezna.gov.hr/fiskalizacija/gotovinski-racuni/tehnicki-podaci/o/tehnicki-podaci). Stari v1.7 nije aktualna implementacijska osnova.
- [Tehničke promjene F1.0](https://porezna.gov.hr/fiskalizacija/gotovinski-racuni/gotovinski-racuni-novosti/o/sustav-fiskalizacije): RSA-SHA1 i TLS 1.1 ukinuti u EDUC 1.7.2026., u PROD od 1.1.2027.
- [eRačun – dokumentacija](https://porezna.gov.hr/fiskalizacija/bezgotovinski-racuni/eracun) i [F2.0 – fiskalizacija/eIzvještavanje](https://porezna.gov.hr/fiskalizacija/bezgotovinski-racuni/fiskalizacija-bezgotovinskih-racuna): preuzeti službene pakete, evidentirati verziju i SHA-256, validirati XSD i nacionalna poslovna pravila te provesti zasebne EDUC testove.

Ograničenje SOAP odgovora od 4 MiB uvedeno je kao zaštita resursa za postojeći F1.0 transport; nije službeni limit Porezne uprave. Validan format JIR-a sam po sebi ne dokazuje autentičnost odgovora; provjera XML potpisa i korelacije još su obvezni. F2.0 nije implementirana ovim sigurnosnim zahvatom.
