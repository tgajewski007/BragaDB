# MySQL: tryb wyniku i transakcje

Połączenie PDO jest współdzielone przez instancje `mysql\DB`. `DB::setBufferedQueries(false)` włącza niebuforowane wyniki kolejnych zapytań; `true` przywraca domyślny tryb buforowany. W długotrwałym procesie ustawienia trzeba jawnie ustalić na granicy zadania. Niebuforowane SELECT zwraca `-1` z `count()` i `getRowAffected()`; w trakcie nieodczytanego wyniku inne SQL, commit lub rollback mogą zgłosić błąd sterownika. Nie ma niejawnego zamykania wyniku. `closeResult()` jawnie zwalnia wynik, a następne `rewind()` wykonuje zapytanie ponownie. Zmianę buforowania należy wykonywać między zapytaniami, po zamknięciu wyniku.

Pierwsze `rewind()` nietkniętego wyniku używa wyniku `query()`. Każdy fetch, również EOF, oznacza wynik jako wykorzystany; kolejne `rewind()` ponawia SQL. `SQL_CALC_FOUND_ROWS` i `FOUND_ROWS()` dotyczą tylko trybu buforowanego; dla DML zwracana jest wartość PDO, dla UPDATE liczba dopasowanych wierszy dzięki `MYSQL_ATTR_FOUND_ROWS`.

`DB::setRequireTransactionForUpdate(true)` włącza kontrolę przed wykonaniem typowego SQL zakończonego `FOR UPDATE`, `FOR UPDATE NOWAIT` lub `FOR UPDATE SKIP LOCKED`, z opcjonalnym średnikiem. Domyślnie jest wyłączona. Nie jest parserem SQL, nie rozpoznaje komentarzy lub dodatkowych klauzul i nie gwarantuje wykrycia każdej blokady. Niezależna kontrola zapisu DAO ma własną konfigurację.

`DB::setLockWaitTimeout($seconds)` ustawia dodatni `innodb_lock_wait_timeout` w bieżącej sesji albo po jej utworzeniu. Wartość zapamiętywana jest dopiero po powodzeniu; nie ma obecnie API resetu sesji do wcześniejszej wartości. `initCommand` pozostaje odrębny. Prawidłowo zakończony commit/rollback czyści `DaoCache`; wcześniej pobrane obiekty nie są cofane.

Początkowe połączenie jest próbowane raz. Rozpoznane zerwanie istniejącej sesji skutkuje `ConnectionBrokenException` z pierwotnym wyjątkiem, bez ponowienia SQL, reconnectu ani czyszczenia cache. Wysłany zapis lub COMMIT może mieć nieznany wynik. Rozpoznawane kody MySQL 2006, 2013 i 2055 wymagają weryfikacji na używanych wersjach PDO/MySQL; kod HY000 sam w sobie nie jest traktowany jako zerwanie.
