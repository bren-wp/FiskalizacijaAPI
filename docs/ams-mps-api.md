# AMS/MPS otkrivanje

Izvori: [AMS v1.4, 9.10.2025.](https://porezna.gov.hr/fiskalizacija/api/dokumenti/142), [MPS v1.3, 8.10.2025.](https://porezna.gov.hr/fiskalizacija/api/dokumenti/141).

`AmsDiscovery::dnsName('9934', $oib, 'EDUC')` formira DNS ime po službenom SHA-256/Base32 postupku. Podržani su OIB (9934) i GLN (0088), bez dokaza vlasništva. `discover()` izvršava stvarni NAPTR upit kroz konfigurirani sistemski resolver; operator mora osigurati ispravan resolver i mrežni pristup. Prihvaća samo jedinstven fiksni HTTPS kandidat (ERACUN ili ERACUN:meta; oba oblika navedena su u specifikaciji). Nema izvršavanja DNS regularnih izraza. Prazan ili nejednoznačan odgovor nije potvrda da primatelj nije registriran.

`metadataUrl($candidate, '9934', $oib, 'Invoice')` formira MPS URL za Invoice ili CreditNote, s RFC3986 enkodiranjem segmenata, uključujući znakove #. To je kandidat, ne autentificirani AS4 endpoint. Ne dohvaćati URL iz DNS-a bez neovisne validacije mrežnog odredišta i politike povjerenja; nije implementirana provjera DNSSEC-a, MPS XAdES potpisa, EV TLS certifikata niti AS4 razmjena. Službeni MPS dokument navodi zaseban XMLDSig profil RSA-SHA1, koji nije jednak F2 XAdES profilu. Lokalni testovi koriste službeni hash vektor i kontrolirane NAPTR zapise; ne dokazuju stvarnu registraciju ili mrežni prihvat.
