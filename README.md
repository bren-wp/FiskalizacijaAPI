# Fiskalizacija by Brendigo

![Fiskalizacija by Brendigo](docs/assets/fiskalizacija.svg)

![PHP](https://img.shields.io/badge/PHP-8.1%2B-777bb4?logo=php&logoColor=white) ![License](https://img.shields.io/badge/license-MIT-blue) ![Status](https://img.shields.io/badge/status-razvoj-orange)

PHP biblioteka za integraciju hrvatske fiskalizacije u poslovne aplikacije, s ciljem potpune podrške fiskalizaciji računa u krajnjoj potrošnji i fiskalizaciji eRačuna.

## Mogućnosti

- 🧾 F1.0: naslijeđeni modeli računa, XML/SOAP i izračun ZKI.
- 🔐 PKCS#12 certifikati i RSA-SHA256 XML potpis; integracijska verifikacija još potrebna.
- 📱 JIR i QR kod za provjeru računa.
- 🔗 F2.0: razvojni cilj, ne predstavljamo naslijeđeni B2C protokol kao implementaciju eRačuna.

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

[Regulatorna matrica i službeni izvori](docs/usklađenost.md) · [Autorska prava](NOTICE.md) · [Licenca](LICENSE)
