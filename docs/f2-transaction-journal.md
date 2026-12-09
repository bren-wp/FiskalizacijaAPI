# Transakcijski F2 dnevnik

Mrežno slanje sada prije cURL-a rezervira ID i trajno zapisuje točne bajtove potpisanog zahtjeva. Primljeni HTTP 200 sadržaj zapisuje se kao nepotvrđeni kandidat, zatim se provjeravaju XSD, potpis, svježina i replay oznake. Tek potom se trajno objavljuje rezultat. `recover($environment,$id)` vraća `not-found`, `unknown` ili `recorded`. `unknown` uključuje eventualno sačuvani zahtjev i nepotvrđeni odgovor; nikada ne znači da je sigurno ponoviti slanje. `recorded` označuje lokalni zapis prethodno obrađenog rezultata, ne novu kriptografsku provjeru.

Zapisi su nepromjenjivi, s AES-256-GCM autentificiranim šifriranjem, atomarnim hard-link objavljivanjem, fflush/fsync datoteke i fsync direktorija. Potreban je lokalni datotečni sustav s podrškom za te operacije; nepodržani sustavi zaustavljaju slanje. Oznake iz prethodne verzije ostaju rezervirane. Između pojedinih faza prekid može ostaviti nepoznati ishod; ne postoji automatski retry ili rollback već obrađene fiskalizacije. Nema obvezne baze podataka. Direktorij 0700 mora biti izvan web root-a; XML i rezultat šifriraju se prije prvog upisa. Operator mora zaštititi ključ, direktorij i backup. Nazivi rezervacija (SHA-256 identifikatora) i metapodaci datotečnog sustava nisu šifrirani. Brisanje zapisa ili vraćanje starog backupa nije moguće spriječiti samo AEAD-om. Power-loss i višestruki hostovi nisu potvrđeni.

Regresijski testovi uključuju lokalno potpisani i autentificirani odgovor te stvarno prisilno zaustavljanje zasebnog PHP procesa nakon trajnog zapisa zahtjeva. Ponovno otvaranje dnevnika mora vratiti nepoznati ishod i odbiti ponovno slanje istog ID-a. Ovaj test nije fizički power-loss test.

## Ključ i kompatibilnost

Konstruktor `new F2ReplayJournal($directory, $keyBytes)` zahtijeva stabilan 32-bajtni slučajni ključ za zapis transakcije. Generirajte ga jednom pomoću `random_bytes(32)` te čuvajte izvan repozitorija i dnevnika u sigurnoj konfiguraciji. Ne generirajte novi ključ za svaki proces. Gubitak ključa znači gubitak mogućnosti dešifriranja. Bez ključa dopuštene su samo rezervacije identifikatora; `begin()` odbija slanje prije rezervacije. Svaki zapis ima verzionirano zaglavlje, 96-bitni slučajni nonce i 128-bitni GCM tag. AAD veže zapis uz direktorij transakcije i naziv datoteke. Nema tihog povratka na plaintext.

Stari plaintext zapisi i rezervacije nisu brisani ni prepisivani. Za eksplicitni oporavak starih zapisa koristite `new F2ReplayJournal($directory, null, true)`; taj način zabranjuje sve upise. Ako direktorij sadrži i šifrirane zapise, za njih je potreban izvorni ključ. Dostupna je kontrolirana offline migracija i rotacija ključa kopiranjem u zaseban direktorij. Nemojte brisati rezervacije ili mijenjati direktorij kako biste ponovno poslali zahtjev. Za fizički power-loss test još nema dokaza.

Prvi šifrirani upis atomarno uspostavlja autentificirani zapis `.key-check`. Svi sljedeći upisi moraju potvrditi isti ključ prije rezervacije novog zahtjeva. Marker je dio sigurnosne kopije dnevnika i ne smije se brisati. Ova zaštita nije obrana od napadača koji može brisati cijeli dnevnik ili vratiti njegovu stariju verziju.

## Offline migracija i rotacija ključa

Zaustavite SVE procese i zakazane poslove koji koriste izvorni ili ciljni dnevnik, uključujući mrežno slanje. Izradite zaštićenu sigurnosnu kopiju i prazan privatni ciljni direktorij na lokalnom datotečnom sustavu. Pozovite:

```php
$result = F2ReplayJournal::migrateOffline($sourceDirectory, $oldKeyBytes, $targetDirectory, $newKeyBytes);
```

Za isključivo stari plaintext dnevnik izvorni ključ može biti null. Za mješoviti ili šifrirani dnevnik potreban je njegov izvorni ključ. Ciljni ključ mora biti 32-bajtni slučajni ključ. Postupak provjerava inventuru svih rezervacija (uključujući prazne) i sadržaja, zamrzava izvor, kopira u novi šifrirani format, provjerava svaki zapis i tek zatim objavljuje autentificirani marker dovršetka. Prekinuti postupak nastavlja se istim putanjama i ključevima, dok je cilj blokiran za redovni API. Nakon stanja ready prebacite sve procese na novi direktorij i ključ; stari izvor ostaje zamrznut. Ne vraćajte stari backup kao aktivan dnevnik nakon novih slanja. Nepublikovane .pending datoteke nisu potvrđeni zapisi i ne promoviraju se, ostaju na izvornom disku. Stari plaintext se ne briše: osigurajte izvornu arhivu i postupak čuvanja/uništavanja prema vlastitim pravilima. Stari checksum nije dokaz kriptografske autentičnosti; migracija ga ne pretvara u dokaz prihvata CIS-a.

Ovo je offline copy-and-verify rotacija, ne online rotacija. Zaustavljanje starih i aktivnih procesa odgovornost je operatora; markeri ne prekidaju već započeti mrežni poziv. Oporavak nakon fizičkog nestanka napajanja nije potvrđen. Nema automatskog brisanja izvora niti vraćanja starih rezervacija.

Cilj se smatra spremnim samo ako oba migracijska markera i marker ključa postoje i prolaze autentifikaciju. Testovi obuhvaćaju i prijenos već evidentiranog potpisanog odgovora, ne samo zahtjeva nepoznatog ishoda. Ne uklanjajte skrivene metapodatke iz backupa.
