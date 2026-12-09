# AMS/MPS otkrivanje

Izvori: [AMS v1.4, 9.10.2025.](https://porezna.gov.hr/fiskalizacija/api/dokumenti/142), [MPS v1.3, 8.10.2025.](https://porezna.gov.hr/fiskalizacija/api/dokumenti/141).

`AmsDiscovery::dnsName('9934', $oib, 'EDUC')` formira DNS ime po službenom SHA-256/Base32 postupku. Podržani su OIB (9934) i GLN (0088), bez dokaza vlasništva. `discover()` izvršava stvarni NAPTR upit kroz konfigurirani sistemski resolver; operator mora osigurati ispravan resolver i mrežni pristup. Prihvaća samo jedinstven fiksni HTTPS kandidat (ERACUN ili ERACUN:meta; oba oblika navedena su u specifikaciji). Nema izvršavanja DNS regularnih izraza. Prazan ili nejednoznačan odgovor nije potvrda da primatelj nije registriran.

`metadataUrl($candidate, '9934', $oib, 'Invoice')` formira MPS URL za Invoice ili CreditNote, s RFC3986 enkodiranjem segmenata, uključujući znakove #. To je kandidat, ne autentificirani AS4 endpoint. Ne dohvaćati URL iz DNS-a bez neovisne validacije mrežnog odredišta i politike povjerenja; nije implementirana provjera DNSSEC-a, MPS XAdES potpisa, EV TLS certifikata niti AS4 razmjena. Službeni MPS dokument navodi zaseban XMLDSig profil RSA-SHA1, koji nije jednak F2 XAdES profilu. Lokalni testovi koriste službeni hash vektor i kontrolirane NAPTR zapise; ne dokazuju stvarnu registraciju ili mrežni prihvat.

## Potpisani MPS metapodaci

MpsMetadataVerifier provjerava cijeli SignedServiceMetadata dokument, jednu enveloped referencu URI="", inclusive C14N, RSA-SHA256/SHA-256 (prilog 2), pin neovisno konfiguriranog certifikata, identitet sudionika i dokumenta, HRMPS OIB-ove, proces, aktivaciju/istek i jedinstvenu EndpointURI adresu. Poglavlje 4.2.1 propisuje SHA-1, a prilog 2 SHA-256; ovaj ograničeni profil namjerno odbija SHA-1. Redirect i EndpointReference varijante nisu podržane. Datumi bez zone interpretiraju se u Europe/Zagreb.

MpsClient($approvedBase,$approvedIPv4,$trustedPolicy,$as4CrlPolicy)->fetch($candidate,$scheme,$identifier,$document) zahtijeva neovisno konfiguriran URL i IPv4 adresu te CRL politiku potpisnika, TLS provjeru hosta i CA, bez proxyja ili redirecta. Ne prihvaća DNS kandidata koji nije odobren. Vraća autentificirane metapodatke, ne potvrdu AS4 dostave. EV TLS svojstvo nije automatski potvrđeno; zasebni PKI lanac i CRL endpoint certifikata obvezno se provjeravaju u mrežnom klijentu; stvarni MPS prihvat i puni XAdES profil ostaju otvoreni. Lokalni testovi koriste stvarno potpisane XML dokumente.

Mrežni MPS klijent prije HTTP poziva zahtijeva zasebnu AS4 CertificateRevocationPolicy konfiguraciju i nakon autentifikacije metapodataka provjerava lanac i opoziv izdvojenog AS4 certifikata. Offline MpsMetadataVerifier može dobiti istu politiku kao posljednji argument. Time se ne dokazuje stvarna AS4 razmjena, namjena certifikata prema potpunom AS4 profilu niti EV TLS svojstvo. Testovi stvarno potpisuju metapodatke i koriste lokalnu CA s opozvanim i neopozvanim endpoint certifikatom.
