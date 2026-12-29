# Migracja braga/db z 4.x do 5.0

Ten dokument opisuje zmiany w `braga/db` i w DAO wygenerowanych współpracującą wersją `braga/dao-generator`. Aktualizację biblioteki i regenerację DAO należy zaplanować razem. Samo zaktualizowanie zależności Composer **nie regeneruje** klas DAO ani nie dostosowuje własnych implementacji.

Opis dotyczy bieżącej implementacji przygotowanej do 5.0. Przed aktualizacją sprawdź dostępność i zgodność wersji obu pakietów; ten dokument nie określa numeru wersji generatora, który zostanie wydany razem z `braga/db` 5.0.

## Czynności przed aktualizacją

1. Sprawdź wymagania środowiska: `braga/db` wymaga PHP **8.3 lub nowszego**, PDO i właściwego sterownika bazy. Uwzględnij także wymagania generatora i aplikacji.
2. Zidentyfikuj wszystkie wygenerowane DAO, również pochodzące z innych pakietów, własne implementacje interfejsu `DAO`, ręczne klasy potomne, nadpisane gettery i settery oraz ręczne zapytania SQL. Przygotuj schemat i aktualny `dao.xml` wykorzystywane do regeneracji.
3. Zaktualizuj `braga/db` i użyj wersji `braga/dao-generator` zgodnej z jego interfejsem. **Przegeneruj wszystkie używane DAO** oraz dostosuj ręczne implementacje i klasy potomne. Nie zakładaj, że aktualizacja wyłącznie części klas jest bezpieczna. Zachowaj i przejrzyj kod biznesowy w klasach obiektów — generator nie nadpisuje istniejących klas `obj`.
4. Sprawdź wygenerowany kod, w szczególności kolizje nazw nowych metod `getOriginal...()` i pól z istniejącymi klasami potomnymi. Przejrzyj bezpośrednie użycie dawnego chronionego cache `$instance`.
5. Dostosuj miejsca używające ręcznej materializacji, nazwanych argumentów `get()` / `getForUpdate()`, `Collection`, `getRowAffected()` i odczytów `FOR UPDATE`, według poniższych wskazówek.
6. Wykonaj testy aplikacji na używanej wersji PHP i docelowym silniku bazy, w tym testy transakcji na niezależnych połączeniach. Zmiany w schemacie wykonuj tylko wtedy, gdy wymagają ich migracje konkretnej aplikacji; samo przejście na 5.0 nie uruchamia ich automatycznie.

## Kontrakt DAO i materializacja

Interfejs `DAO` wymaga metod statycznych `get($idDAO = null)`, `getForUpdate($idDAO = null)` i `getByDataSource(DataSource $db, bool $forUpdate = false)`, a także instancyjnej `getKey()`. Drugi parametr `getByDataSource()` jest opcjonalny dla wywołującego, ale implementacja interfejsu musi mieć zgodną sygnaturę. Stare wygenerowane klasy i własne implementacje trzeba przegenerować lub dostosować przed załadowaniem z nowym interfejsem.

W nowo wygenerowanych DAO parametr metod `get()` i `getForUpdate()` nazywa się `$idDAO`. Wywołania pozycyjne pozostają właściwe; nazwane argumenty używające dotychczasowej nazwy pola, np. `get(idKlienta: 1)`, należy zmienić na `get(idDAO: 1)`.

`Collection` przyjmuje opcjonalny trzeci argument `?bool $forUpdate`. Zalecane jest jawne przekazanie trybu:

```php
$collection = new Collection($db, $prototype, false);
```

Przy `null` kolekcja odczytuje raz publiczne `isForUpdate()` prototypu, jeżeli jest dostępne; w przeciwnym razie używa `false`. To rozwiązanie przejściowe. Dla ręcznej materializacji wyniku blokującego należy przekazać `getByDataSource($db, true)`. **Sama flaga nie dodaje `FOR UPDATE` do SQL i nie tworzy blokady** — zapytanie, transakcja i połączenie muszą zapewnić właściwą blokadę.

Generator obsługuje pojedynczy PK. Złożony PK jest odrzucany podczas reverse / walidacji modelu; należy osobno rozwiązać takie tabele w aplikacji. Reverse nadal pomija tabele bez PK. Prefiks błędów generowanych DAO konfiguruje się dla projektu jako dwie litery i dwukropek, np. `BW:`; tabela ma unikalny w projekcie prefiks z trzema cyframi, np. `BW:101`, dający kod w postaci `BW:10105` i liczbowy kod `10105`. Starsze konfiguracje i XML spoza tego formatu wymagają dostosowania przed regeneracją.

## Cache DAO i transakcje

Nowo wygenerowane DAO korzystają ze wspólnego `braga\db\DaoCache`. Cache jest domyślnie włączony: limit wynosi **100 wpisów na encję** oraz **10 000 globalnie**. Limity są niezależne; po osiągnięciu dowolnego z nich nowe wpisy nie są dodawane, a istniejące pozostają. Dodatnie zmniejszenie limitu nie usuwa już zapisanych obiektów. `null` oznacza brak danego limitu; ustawienie któregokolwiek limitu na `0` czyści cały cache i blokuje dodawanie wpisów, dopóki ten limit nie zostanie zmieniony.

```php
use braga\db\DaoCache;

DaoCache::setGlobalLimit(0);       // wyłączenie i wyczyszczenie cache
DaoCache::setGlobalLimit(10000);   // ponowne dopuszczenie wpisów
DaoCache::setEntityLimit(100);     // limit stosowany osobno do każdej encji
DaoCache::clear();                 // usuwa wpisy, nie zmienia limitów
```

Ustawienia i cache są statyczne w procesie PHP. W długotrwałym workerze ustal je jawnie na granicy zadania; `clear()` nie przywraca wartości domyślnych limitów. Nowy przełącznik nie steruje starymi klasami DAO, które nadal mają własny `$instance`.

Zwykły `get($id)` może zwrócić istniejący obiekt bez SQL. Zwykła materializacja trafienia w cache nie nadpisuje jego niezapisanych zmian. Przy wyłączonym lub pełnym cache kolejne odczyty tego samego PK mogą zwrócić różne obiekty; aplikacja odpowiada za ich niezależne zmiany i konflikty zapisu.

Przy pierwszym odczycie `getForUpdate()` dla istniejącego zwykłego wpisu cache bieżący obiekt może zostać odświeżony danymi z blokującego zapytania, co może zastąpić jego niezapisane zmiany. Kolejny odczyt już oznaczonego wpisu może zwrócić go z cache. Dlatego odczyty blokujące wykonuj w prawidłowo zarządzanej transakcji; pole `forUpdate` samo w sobie nie jest dowodem istnienia blokady.

Po pomyślnym `commit()` lub `rollback()` **MySQL i PostgreSQL** czyszczą nowy cache, gdy rzeczywiście kończą transakcję. Nie zmienia to pól obiektów już zachowanych przez aplikację ani nie cofa ich stanu PHP. Po rollbacku lub commicie nie traktuj starej referencji jako dowodu aktualności danych lub posiadania blokady. Bezpośrednie SQL, triggery i operacje wykonane poza mechanizmami frameworka mogą wymagać jawnego `DaoCache::clear()`.

Cache jest wspólny dla encji i PK, bez osobnego wpisu dla każdej klasy potomnej. Jeśli istniejący obiekt nie spełnia deklarowanego typu `static` metody wywołanej na innej klasie, PHP może zgłosić `TypeError`; aplikacja odpowiada za kolejność i zgodność używanych klas.

API `DaoCache` przyjmuje klucze `int|string`. Jeśli aplikacja używa ułamkowych kluczy liczbowych lub typów wymagających niejawnej konwersji, sprawdź ich zgodność przed migracją: konwersja do klucza całkowitego może utracić precyzję i spowodować kolizję wpisów.

## Zapis, klucz główny i oryginalne wartości

- Po `INSERT` obiekt nie jest dodawany do cache. Po udanym zapisie otrzymuje wygenerowany PK, o ile dotyczy go automatyczne numerowanie, oraz migawkę oryginalnych wartości. Kolejny odczyt może zwrócić inną instancję.
- Po odczycie lub `INSERT` PK jest traktowany jako niezmienny. Zmiana PK istniejącego obiektu przed `UPDATE` lub `DELETE` powoduje wyjątek przed wykonaniem operacji.
- `UPDATE` i `DELETE` oczekują dokładnie jednego dopasowanego wiersza; brak rekordu jest błędem. Przejrzyj obsługę wyjątków w aplikacji.
- Kody i prefiksy części wyjątków zostały zmienione. Sprawdź integracje i obsługę błędów, które porównują `getCode()`, klasę wyjątku albo tekst komunikatu; zachowaj jawnie wymagane przez aplikację stałe kody.
- `UPDATE` bez oznaczenia odczytu do aktualizacji domyślnie zachowuje dotychczasowe logowanie `SaveWithoutLock` i wykonuje zapis. Opcjonalny tryb ścisły zgłasza wyjątek przed `UPDATE`:

  ```php
  \braga\db\DaoWritePolicy::setRequireLock(true);
  ```

  Domyślnie opcja jest wyłączona. Jest niezależna od kontroli SQL `FOR UPDATE` w sterowniku MySQL.
- Nowo wygenerowane DAO udostępnia `getOriginalNazwaPola()` dla kolumn. Nowy obiekt zwraca `null` do pierwszego udanego zapisu. Po hydratacji oraz udanym `INSERT` / `UPDATE` oryginał jest migawką wartości pola obiektu po normalizacji setterów; nie jest ponownym odczytem bazy. Nadpisany getter może zwracać inną wartość niż pole. Trigger lub konwersja serwera również mogą zmienić rzeczywistą wartość w bazie. Rollback nie cofa tej migawki w posiadanym obiekcie.

## MySQL

- Domyślny wynik jest buforowany. `\braga\db\mysql\DB::setBufferedQueries(false)` włącza niebuforowane wyniki kolejnych zapytań; `true` przywraca buforowanie. Zmianę wykonuj między zapytaniami, po zamknięciu wyniku.
- Dla niebuforowanego SELECT `count()` kolekcji i `getRowAffected()` zwracają `-1`. Otwarty, nieodczytany wynik może uniemożliwić inne SQL, commit lub rollback na tym samym połączeniu. `closeResult()` jawnie zwalnia wynik. Cache DAO, bufor PDO i obiekty zachowane przez aplikację są oddzielnymi źródłami zużycia pamięci; `toArray()` celowo zatrzymuje cały zbiór.
- Pierwsze `rewind()` nietkniętego wyniku wykorzystuje wynik `query()` bez ponownego SQL. Po dowolnej próbie pobrania, również po pustym wyniku, następne `rewind()` wykonuje zapytanie ponownie. Sprawdź kod zależny od powtórnej iteracji i blokad.
- Dla DML `getRowAffected()` zwraca wynik PDO bez dotychczasowego maskowania zera jako jedynki. Dzięki `PDO::MYSQL_ATTR_FOUND_ROWS` zwykły UPDATE zwraca liczbę **dopasowanych** wierszy, również gdy wartości się nie zmieniły. Przejrzyj ręczne użycie `getRowAffected()`, w tym `INSERT IGNORE`.
- `DB::setRequireTransactionForUpdate(true)` opcjonalnie wymaga aktywnej transakcji dla rozpoznanych typowych zapytań zakończonych `FOR UPDATE`. Kontrola jest domyślnie wyłączona i nie jest pełnym parserem SQL. `DB::setLockWaitTimeout($seconds)` ustawia dodatni sesyjny timeout InnoDB; brak osobnego API przywracającego wcześniejszą wartość.
- Początkowe połączenie jest próbowane raz. Przy rozpoznanym zerwaniu istniejącej sesji zgłaszany jest `ConnectionBrokenException` z pierwotnym wyjątkiem, bez automatycznego ponowienia SQL, reconnectu ani czyszczenia cache. Wynik wysłanego zapisu lub COMMIT może być nieznany. Programista odpowiada za dalszą obsługę; inne błędy PDO mogą pozostać `PDOException`.

Pełniejszy opis opcji znajduje się w `docs/mysql-options.md`.

## PostgreSQL i Oracle

W nowym generatorze PostgreSQL pojedynczy automatyczny PK jest rozpoznawany dla `GENERATED ALWAYS AS IDENTITY`, `GENERATED BY DEFAULT AS IDENTITY`, `serial` i `bigserial`. DAO pobiera ID z `INSERT ... RETURNING` zamiast polegać na ostatniej sekwencji sesji. Kolumny obliczeniowe `is_generated = ALWAYS` są pomijane w generowanych `INSERT` i `UPDATE`. Obsługa nadpisywania `IDENTITY` poza PK nie jest częścią tego zakresu. Więcej: `Doc/postgresql-identity.md` w repozytorium generatora.

Podczas testów PostgreSQL wykryto osobny problem: wygenerowany setter kolumny `boolean`, zmapowanej na typ liczbowy, może przekształcić wartość logiczną na `null`. Przed migracją sprawdź użycie kolumn boolean w swojej aplikacji; nie należy zakładać, że problem jest już rozwiązany.

Oracle nie przeszedł porównywalnej weryfikacji integracyjnej. Jego sterownik nie czyści obecnie nowego `DaoCache` w `commit()` i `rollback()` tak jak MySQL i PostgreSQL. Przed użyciem 5.0 z Oracle wymagane są osobne dostosowanie i testy; nie zakładaj tej samej semantyki transakcji.

## Lista kontroli po migracji

- Sprawdź ładowanie wszystkich DAO, zgodność interfejsów oraz wywołania z nazwanymi argumentami.
- Przetestuj `get`, kolekcje, relacje, zapis, usunięcie, zmianę PK i oryginalne wartości. Uwzględnij klasy z nadpisanymi getterami / setterami oraz ręczny SQL.
- Na dwóch niezależnych połączeniach sprawdź `FOR UPDATE`, konkurencyjne blokady, commit, rollback i ponowną transakcję. Zbadaj zachowanie referencji trzymanych przez aplikację.
- Dla MySQL sprawdź liczbę dopasowanych wierszy, buforowane i niebuforowane wyniki, `count()`, przerwanie i ponowne iterowanie oraz obsługę zerwania połączenia. Dla PostgreSQL sprawdź używane typy kolumn, w tym boolean i automatyczne PK.
- Zmierz pamięć i czas na reprezentatywnych danych przy wymaganych ustawieniach cache i buforowania. Nie traktuj `toArray()` jako przetwarzania strumieniowego.

Dotychczasowe sprawdzenia obejmowały m.in. porównanie wygenerowanych klas MySQL, wybrane operacje PostgreSQL na wersji 18.3 i testy na PHP 8.3 / 8.4. Nie stanowią one pełnego testu każdej aplikacji ani wszystkich wersji serwerów i sterowników.
