# Minos — moderacja postów dla MyBB

Wtyczka do forum MyBB 1.8, która każdy nowy post i wątek zatrzymuje w kolejce moderacji,
wysyła jego tekst do bramy Wergiliusza, a werdykt odesłany przez bramę stosuje sama:
bezpieczny post publikuje, ocenzurowany publikuje z zamaskowanymi fragmentami,
zablokowany zostawia w kolejce albo usuwa — tak, jak ustawi administrator. Część projektu
Minos.

> **Stan:** trasa B2B bramy jest otwarta produkcyjnie od 25 października 2026 r. Klucz i
> sekret webhooka wydaje operator bramy. Bez klucza wtyczkę można wypróbować z atrapą
> bramy (opis dla programistów: `docs/development.md`).

## Jak to działa

1. Użytkownik wysyła nowy post albo wątek. Wtyczka prosi MyBB, żeby potraktował go jak
   post użytkownika pod moderacją: post trafia do zwykłej kolejki moderacji forum
   (niewidoczny, liczniki forum nie uwzględniają go aż do publikacji — dokładnie jak przy
   ręcznej moderacji).
2. Wtyczka wysyła tekst postu do bramy (`POST /api/v1/b2b/oceny`). Brama odpowiada od
   razu, że przyjęła post do oceny; autor czeka na tę odpowiedź najwyżej 10 sekund. Gdy
   brama przed chwilą poprosiła o ponowienie (limit, przeciążenie, `503`) albo nie
   odpowiedziała, wtyczka do chwili, którą wskazała brama (bez wskazania — przez minutę),
   nie wysyła postów w żądaniu autora: autor nie czeka, a post wyśle zadanie.
3. Po ocenie brama odsyła werdykt na adres webhooka forum,
   `https://<adres-forum>/minos-webhook.php`, podpisany sekretem webhooka. Wtyczka sprawdza
   podpis i stosuje werdykt.
4. Co 5 minut zadanie MyBB „Minos — moderacja postów” ponawia wysyłkę postów, których
   brama chwilowo nie przyjęła, wysyła poprawione przez autorów posty czekające na werdykt
   i stosuje tryb awaryjny do postów, dla których werdykt nie nadszedł w czasie
   oczekiwania. Wysyła też zgłoszenia błędnych werdyktów i wycofania zgody na
   przekazywanie tekstów (niżej, „Zgłaszanie błędnych werdyktów”).

## Wymagania

- MyBB 1.8 (sprawdzone na 1.8.41: test automatyczny instaluje prawdziwe forum MyBB 1.8.41
  na MySQL i PostgreSQL i przechodzi na nim całą drogę postu — wstrzymanie, wysyłkę,
  podpisany werdykt, maskę, wyłączenie i odinstalowanie) i PHP 7.4 lub nowszy
  z rozszerzeniami `curl` i `json`.
- Forum pod adresem **HTTPS z nazwą domeny**, osiągalnym z internetu. Brama doręcza
  werdykty tylko na `https://`, tylko na nazwy hostów z listy klucza i nie podąża za
  przekierowaniami — adres webhooka musi odpowiadać bezpośrednio (bez przekierowania
  z `http` na `https` ani z `www` na domenę bez `www`).
- Klucz B2B (`wgb2b_…`) i sekret webhooka, wydane przez operatora bramy. Sekret jest
  pokazywany tylko raz, przy wydaniu klucza.
- **Osobny klucz dla kopii testowej forum.** Nie wpisuj klucza i sekretu forum produkcyjnego
  w kopii testowej: jej posty zużywałyby limity klucza produkcji, a brama doręcza werdykty
  na adres webhooka zapisany przy kluczu, czyli na forum produkcyjne. Tam werdykt dla posta
  kopii trafiłby na post o tym samym numerze — jeśli taki akurat czeka na werdykt, zostałby
  w kolejce dla człowieka (tekst inny niż wysłany do oceny). Poproś operatora bramy
  o osobny klucz z adresem webhooka kopii.
- Działające zadania MyBB. Bez dodatkowej konfiguracji MyBB uruchamia je przy okazji ruchu
  na forum, więc na cichym forum ponowienia i tryb awaryjny czekają na odwiedzających.
  Zalecamy prawdziwy cron, np. `* * * * * php /ścieżka/do/forum/task.php` — przy każdym
  wywołaniu z wiersza poleceń MyBB uruchamia najbliższe zaległe zadanie.

## Instalacja

1. Pobierz paczkę `minos-mybb-<wersja>.zip` (albo zbuduj ją poleceniem
   `bin/build-zip.sh`).
2. Skopiuj **zawartość katalogu `Upload/`** do katalogu głównego forum. Trafią tam:

   | Plik lub katalog | Po co |
   |---|---|
   | `minos-webhook.php` | adres, na który brama odsyła werdykty |
   | `inc/plugins/minos.php` | wtyczka |
   | `inc/plugins/minos/` | klasy wtyczki i dołączona biblioteka `client-php` (`vendor/`) |
   | `inc/tasks/minos.php` | zadanie wykonywane co 5 minut |
   | `inc/languages/polish/minos.lang.php` | teksty wtyczki |
   | `inc/languages/english/minos.lang.php` | te same teksty po polsku — MyBB sięga po ten plik, gdy pakiet językowy forum nie ma własnego |

3. W panelu administratora: **Konfiguracja → Wtyczki → „Minos — moderacja postów” →
   Zainstaluj i aktywuj**. Instalacja tworzy grupę ustawień, pięć tabel
   (`<prefiks>minos_pending`, `_log`, `_reports`, `_withdrawals` i `_relayed`) i zadanie.
4. **Konfiguracja → Ustawienia → Minos — moderacja postów**: wpisz klucz API i sekret
   webhooka, wybierz profil oceny i tryb awaryjny, a na końcu ustaw **Włączona = tak**.
   Świeża instalacja startuje wyłączona.
5. Przekaż operatorowi bramy adres webhooka do zapisania przy kluczu:
   `https://<adres-forum>/minos-webhook.php`. Wtyczka pokazuje go w opisie wtyczki,
   w opisie grupy ustawień i przy polu sekretu.
6. Napisz próbny post jako zwykły użytkownik. W **Narzędzia i konserwacja → Dzienniki →
   Minos — dziennik** widać posty, które wymagają uwagi (czekające na werdykt, zatrzymane
   w kolejce, opublikowane bez oceny — pełna lista niżej, w „Panel administratora”), oraz
   dziennik zdarzeń; post opublikowany po werdykcie `bezpieczne` znika z tej listy (post
   z sygnałem „wsparcie” ma własną listę na tej stronie i zgłoszenie w panelu moderatora).

**Aktualizacja do nowej wersji**: dezaktywuj wtyczkę, podmień pliki i aktywuj ją ponownie.
Aktywacja dodaje tabele i kolumny, których wymaga nowa wersja (dane zostają). Do tego czasu
nowa wersja tylko zatrzymuje nowe posty w kolejce moderacji: niczego nie wysyła, nie stosuje
werdyktów (brama dostaje `503` i ponawia je) ani trybu awaryjnego, a komunikat na każdej
stronie panelu mówi, co zrobić. Posty zatrzymane w tym czasie rozstrzyga człowiek. Posty, które czekały na werdykt w czasie
dezaktywacji, wtyczka wysyła ponownie przy pierwszym przebiegu zadania. Aktualizacja nigdy
nie włącza zgody na przekazywanie tekstów postów; jeśli ta zgoda jest włączona, dezaktywacja
wycofuje teksty przekazane dotąd (niżej, „Zgłaszanie błędnych werdyktów”).

## Ustawienia

| Ustawienie | Znaczenie | Domyślnie |
|---|---|---|
| Włączona | Wyłączona wtyczka nic nie robi: nie zatrzymuje nowych postów, nie stosuje werdyktów ani trybu awaryjnego. Posty już zatrzymane zostają w kolejce moderacji dla ludzi, a werdykty doręczone w tym czasie przepadają. Wyjątek: wycofanie zgody na przekazywanie tekstów postów wtyczka kończy także wyłączona. | nie |
| Adres bramy | Adres bramy Wergiliusza. Musi zaczynać się od `https://` (`http://` tylko dla atrapy bramy na tym samym komputerze). | `https://gateway.wergiliusz.app` |
| Klucz API | Klucz B2B `wgb2b_…`. Po zapisaniu panel pokazuje tylko jego początek. Puste pole przy zapisie zostawia zapisany klucz; pole „Usuń zapisaną wartość” go kasuje. Klucza, pod którym przekazano teksty postów do sprawdzenia przez człowieka, nie da się zmienić ani usunąć przed ich wycofaniem (niżej, „Zgłaszanie błędnych werdyktów”). | — |
| Sekret webhooka | Sekret do sprawdzania podpisu werdyktów: 16–256 widocznych znaków ASCII, bez spacji (sekret w innej postaci wtyczka traktuje jak brak sekretu: webhook odpowiada `401`, a komunikat w panelu mówi o złym formacie). Zapisywany i pokazywany jak klucz. | — |
| Profil oceny | `forum_adult` (forum dla dorosłych) albo `forum_teen` (forum dla dzieci i młodzieży). Musi być na liście profili klucza. | `forum_adult` |
| Tryb awaryjny | Co zrobić z postem bez werdyktu: **zostawić w kolejce moderacji** (fail-closed) albo **opublikować bez oceny** (fail-open). | fail-closed |
| Czas oczekiwania na werdykt | Minuty, po których post bez werdyktu dostaje tryb awaryjny. **Najmniej 20**: brama próbuje doręczyć werdykt do chwili krótko przed upływem 15 minut od przyjęcia postu (przy domyślnych ustawieniach bramy około 12 minut), a reszta to zapas; mniejsza wartość jest traktowana jak 20. **Najwięcej 1440** (doba); większa jest traktowana jak 1440. | 20 |
| Post ocenzurowany | **Opublikuj zamaskowany tekst** albo **zostaw w kolejce moderacji**. | opublikuj |
| Post zablokowany | **Zostaw w kolejce moderacji** albo **usuń (miękko)** — moderator może go przywrócić. Post z sygnałem „wsparcie” nigdy nie jest usuwany — zostaje w kolejce albo opublikowany. | zostaw w kolejce |
| Fora | Fora, w których wtyczka moderuje nowe posty. | wszystkie |
| Pomijaj moderatorów | Posty moderatorów, supermoderatorów i administratorów trafiają na forum bez oceny. | tak |
| Powiadamiaj subskrybentów o postach opublikowanych przez wtyczkę | Subskrybenci wątku i działu dostają o poście opublikowanym przez wtyczkę to samo powiadomienie (e-mail albo prywatną wiadomość), które MyBB wysyła o poście widocznym od razu — opis niżej. Wyłącz, jeśli inna wtyczka już je wysyła. | tak |
| Przekazuj tekst postu do sprawdzenia przez człowieka | Zgoda na wysyłanie **tekstu postu** razem ze zgłoszeniem błędnego werdyktu — niżej, „Zgłaszanie błędnych werdyktów”. Włącza ją wyłącznie człowiek, nigdy instalacja ani aktualizacja. Ustawienie „nie” cofa zgodę. | **nie** |

Gdy wtyczka jest włączona, ale czegoś brakuje (klucza, sekretu, poprawnego adresu bramy,
znanego profilu), nie wysyła postów do oceny: każdy nowy post od razu dostaje tryb
awaryjny, a każda strona panelu administratora mówi, czego brakuje.

**Klucz i sekret zapisuj przy aktywnej wtyczce.** Zapisuje je kod wtyczki, więc przy
dezaktywowanej wtyczce pola klucza i sekretu są wyłączone (z informacją, dlaczego) —
wpisana wartość i tak nie zostałaby zapisana.

## Które posty trafiają do oceny

Nowe posty i wątki pisane przez użytkowników i gości na forum, a także poprawki postów, które
czekają na werdykt (niżej). Wtyczka **nie** dotyka: szkiców, edycji opublikowanych postów,
postów moderatorów (gdy tak ustawiono), postów w forach spoza wyboru ani
postów, które MyBB i tak kieruje do ręcznej moderacji (forum moderuje nowe posty albo
użytkownik jest pod moderacją) — o tych decydują ludzie, tak jak ustawiono forum.

## Co jest wysyłane, a czego wtyczka nigdy nie wysyła

Wysyłane jest tylko:
- identyfikator `mybb:<numer postu>` (po poprawce postu czekającego na werdykt:
  `mybb:<numer postu>.<numer wersji>`) — bez żadnej treści;
- tekst postu **taki, jaki widzą czytelnicy**, tylko pierwsze 3000 znaków (limit bramy).
  Na początku to, co czytelnik widzi nad postem: przy nowym wątku jego tytuł, a gdy wątek
  ma ankietę — także jej pytanie i opcje; przy odpowiedzi jej własny temat, jeśli autor
  zmienił domyślne „RE: <tytuł wątku>” (MyBB pokazuje temat odpowiedzi w widoku drzewa,
  w wynikach wyszukiwania, w wersji do druku i w podpowiedzi numeru postu). Sam tytuł
  albo sam temat nigdy nie jest wysyłany: post, którego treść nie ma tekstu, a wątek nie ma
  ankiety, od razu dostaje tryb awaryjny (niżej). Wtyczka odtwarza to, co MyBB pokazuje na
  stronie:
  - na forum bez HTML (domyślnie) znaki `<…>` są zwykłym tekstem i zostają w całości;
    na forum z HTML znaczniki znikają, ale tekst z atrybutów `alt` i `title` zostaje;
    znaczniki `<script>` i `<style>` MyBB pokazuje tam jako zwykły tekst (razem z tym, co
    między nimi), więc tak są wysyłane, a komentarzy HTML (`<!-- … -->`) czytelnik nie
    widzi, więc nie są wysyłane;
  - cytat `[quote=NAZWA]` staje się „NAZWA napisał(a):” i cytowanym tekstem;
    `[url=ADRES]opis[/url]` — samym „opis”, bo adresu czytelnik nie widzi (link jest
    liczony w sygnałach antyspamowych); obrazek, który MyBB pokazuje jako obrazek
    (`[img]ADRES[/img]`, na forum z HTML `<img>`), nie jest wysyłany ani on, ani jego adres
    — zostaje tylko jego tekst zastępczy, widoczny, gdy obrazek się nie wczyta: przy
    `[img]` ostatni człon adresu (np. `obrazek.png`), skrócony jak w MyBB, a na forum
    z HTML `alt`/`title`; sam obrazek bez innego tekstu nadal nie jest tekstem do oceny;
    adres, który czytelnik widzi
    (goły adres, `[url]ADRES[/url]`, `[img]` przy wyłączonym MyCode obrazków — MyBB
    pokazuje go wtedy jako link), jest tekstem i linkiem; film obok innego tekstu — samym
    adresem;
  - MyCode, którego MyBB nie rozpozna (nieznany znacznik, znacznik bez pary, forum
    z wyłączonym MyCode), zostaje dosłownie — tak jak widzi go czytelnik;
- profil oceny;
- sygnały antyspamowe: liczba linków w poście, domeny tych linków (najwyżej 10, np.
  `example.com`; adres obrazka nie jest linkiem i nie jest liczony; link to goły adres
  albo adres z `[url=ADRES]opis[/url]` i `[url]ADRES[/url]` — także bez `http://`, który
  MyBB wtedy dopisuje, i z innym schematem, np. `ftp://`) i — dla zarejestrowanego autora — czy to jego pierwszy post: czy licznik
  postów jego konta w MyBB wynosił 0, gdy post był wysyłany pierwszy raz (ponowienie
  wysyła tę samą wartość, a dla gościa ten sygnał nie jest wysyłany).

**Nigdy** nie są wysyłane: adres e-mail, adres IP, nazwa ani numer użytkownika, załączniki
ani dalsza część postu ponad 3000 znaków.

Osobno, dopiero po decyzji moderatora, wysyłane są zgłoszenia błędnych werdyktów: etykiety
i numer postu, a jego tekst tylko za zgodą — patrz „Zgłaszanie błędnych werdyktów”.

## Werdykty

| Werdykt bramy | Co robi wtyczka |
|---|---|
| `bezpieczne` | publikuje post (zatwierdza go jak moderator; liczniki forum, wątku i użytkownika są przeliczane) |
| `ocenzurowane` | publikuje tekst z zamaskowanymi fragmentami (`█`) albo zostawia post w kolejce — według ustawienia |
| `zablokowane` | zostawia post w kolejce moderacji albo usuwa go miękko — według ustawienia |
| `nieocenione` | tryb awaryjny |
| `wsparcie` | niezależnie od werdyktu: autor może potrzebować wsparcia, nie kary — wtyczka zgłasza post moderatorom (niżej, „Sygnał wsparcia”) i nigdy sama go nie usuwa ani nie ukrywa |

**Post dłuższy niż 3000 znaków**: brama oceniła tylko jego początek, więc werdykt
`bezpieczne` nie wystarcza do publikacji — post dostaje tryb awaryjny (fail-closed: zostaje
w kolejce; fail-open: zostaje opublikowany). Uwagę „wpis dłuższy niż 3000 znaków — oceniono
początek” widać przy poście w kolejce moderacji (niżej, „W kolejce moderatora”) i w dzienniku
wtyczki (Minos — dziennik, lista postów wymagających uwagi, kolumna „Werdykt”). Werdykt
`zablokowane` działa normalnie, a `ocenzurowane` zawsze zostawia taki post w kolejce.

Brama maskuje tekst, który zobaczyli czytelnicy, więc wtyczka publikuje zamaskowany tekst
tylko wtedy, gdy jest on **dokładnie** tym, co wysłała, z niektórymi znakami zastąpionymi
przez `█`, a post jest zwykłym tekstem. **Post z formatowaniem (MyCode, cytat, link)
zostaje w kolejce, a zamaskowany tekst widać przy poście w kolejce moderacji i w dzienniku**
(Minos — dziennik, kolumna „Tekst zamaskowany przez bramę”). Tak samo zostaje w kolejce zwykły tekst z nadmiarowymi
białymi znakami — podwójnymi spacjami, tabulatorami, twardymi spacjami, spacjami na
początku lub końcu wiersza albo więcej niż jednym pustym wierszem z rzędu: wtyczka wysyła
go z takimi odstępami ściśniętymi, więc maska nie odpowiada zapisanej treści znak w znak
(różnica samych końców wiersza CR/LF nie przeszkadza). Oryginał opublikowanego postu zostaje w tabeli wtyczki
przez 30 dni od decyzji, tak samo jak zamaskowany tekst postu, który został w kolejce. Post ocenzurowany zawsze zostaje w kolejce, gdy: był dłuższy niż 3000
znaków, brama zamaskowała coś w tytule wątku, w temacie odpowiedzi albo w ankiecie (wtyczka
nigdy ich nie zmienia), zamaskowany tekst różni się od wysłanego
czymś innym niż znaki `█` (inna długość, inne litery), brama nie przysłała zamaskowanego
tekstu albo nie udało się zapisać zamaskowanej treści.

Werdykt dotyczy tylko tekstu, który wtyczka wysłała: przed zastosowaniem każdego werdyktu
wtyczka porównuje skrót (SHA-256) wysłanego tekstu z tekstem postu w tej chwili — sam
tekst nie jest przechowywany. Jeśli treść zmieniła się z pominięciem edycji (np. przez inną
wtyczkę), werdykt nie jest stosowany: post zostaje w kolejce dla człowieka („tekst postu
inny niż wysłany do oceny”), a post opublikowany wcześniej w trybie fail-open zostaje taki,
jaki jest — opublikowany, także gdy spóźniony werdykt to `zablokowane` — i znika z listy
postów opublikowanych bez oceny. Tak samo po aktualizacji wtyczki, która zmienia sposób
odczytu tekstu (np. linków z opisem albo obrazków): post wysłany przed aktualizacją
i opublikowany w trybie fail-open nie wraca do kolejki po spóźnionym werdykcie; trzeba go
sprawdzić ręcznie.

Jeśli moderator zdąży zatwierdzić albo usunąć post, zanim nadejdzie werdykt, wtyczka go nie
rusza — decyzja człowieka wygrywa.

**Poprawka postu czekającego na werdykt.** Werdykt o poprzednim tekście nie ma już
zastosowania, więc bez względu na to, kto poprawił post — autor czy moderator — wtyczka
wysyła poprawiony tekst do oceny jeszcze raz, jako kolejną wersję (`mybb:<numer postu>.1`,
`.2`…), z nowym czasem oczekiwania. Wysyła ją zadanie przy najbliższym przebiegu, nie żądanie
osoby, która go poprawiła. Werdykt o wcześniejszej wersji, jeśli jeszcze nadejdzie, jest
pomijany. Tak samo po poprawce postu, który tryb awaryjny zostawił w kolejce, bo werdykt nie
nadszedł w czasie, brama odrzuciła wysyłkę z powodu błędu konfiguracji, nie udało się odczytać
tekstu albo post nie miał tekstu do oceny. Zapisanie postu bez zmiany treści niczego nie
wysyła: werdykt, który jest w drodze, nadal dotyczy tego tekstu.

Moderator, który poprawił post i chce sam o nim zdecydować, zatwierdza go albo usuwa: wtyczka
już go wtedy nie wysyła, a werdyktu nie stosuje. Post, który tylko poprawił, dostanie werdykt
o nowym tekście (np. `bezpieczne` go opublikuje).

Własny post w kolejce moderacji autor może poprawić tylko wtedy, gdy forum na to pozwala
(ustawienie MyBB `showownunapproved`, domyślnie wyłączone); poza tym poprawiają go
moderatorzy.

## W kolejce moderatora

W panelu moderatora, w **kolejce moderacji** (posty i wątki czekające na moderację), pod
każdym postem, który zatrzymała wtyczka, jest wiersz „Minos:” ze stanem postu (np. czeka na
werdykt, w kolejce moderacji), werdyktem bramy albo powodem, dla którego post czeka
(np. brak werdyktu w czasie, błąd konfiguracji, post bez tekstu), kategoriami, uwagą
„wpis dłuższy niż 3000 znaków — oceniono początek”, sygnałem „wsparcie” i — przy poście
ocenzurowanym, którego maski nie dało się opublikować — tekstem zamaskowanym przez bramę.
Posty, które MyBB zatrzymał sam (np. forum moderuje wszystkie posty), nie mają tego
wiersza. Wtyczka dopisuje go do listy, którą buduje MyBB (do wiersza z przyciskami
„zatwierdź / usuń / ignoruj” danego postu); w motywie, który zachował te przyciski, ale
nie wiersz tabeli, uwagi trafiają na koniec listy, każda z numerem postu, a w motywie bez
tych przycisków uwag nie ma.

## Sygnał wsparcia

Gdy brama zasygnalizuje przy poście, że jego autor może potrzebować wsparcia (`wsparcie`,
np. przy treści o samookaleczeniu), wtyczka — niezależnie od werdyktu — dodaje
**zgłoszenie w panelu moderatora** (Panel moderatora → Zgłoszona zawartość, z powodem
„Inny” i komentarzem „Minos — wsparcie: …”), widoczne dla moderatorów tego działu,
supermoderatorów i administratorów; MyBB pokazuje im też u góry każdej strony informację
o nieprzeczytanym zgłoszeniu. Zgłoszenie nie zawiera treści postu, klucza ani sekretu.
Post z tym sygnałem **nigdy nie jest automatycznie usuwany, odrzucany ani ukrywany**:
zostaje w kolejce albo zostaje opublikowany, aż zdecyduje człowiek — werdykt
`zablokowane` zostawia go w kolejce także przy ustawieniu „usuń (miękko)”, a werdykt,
który przyjdzie po publikacji bez oceny (fail-open), nie cofa go do kolejki. Wtyczka nigdy
nie pisze do autora postu. Posty z sygnałem są też na osobnej liście w dzienniku wtyczki.

Zgłoszenie przychodzi także wtedy, gdy człowiek zdecydował pierwszy: moderator zatwierdził,
albo usunął post, zanim przyszedł werdykt (również po czasie oczekiwania albo po publikacji
bez oceny), albo ktoś poprawił post i werdykt dotyczy jego poprzedniej wersji.
Komentarz zgłoszenia mówi wtedy, że werdykt przyszedł po decyzji moderatora lub edycji
postu. Reszty takiego werdyktu wtyczka nie stosuje: post zostaje widoczny, usunięty albo
w kolejce — tak, jak zostawił go człowiek. Powtórzona dostawa tego samego werdyktu nie
dodaje drugiego zgłoszenia, także gdy moderator zamknął już pierwsze. Gdy werdykt
przychodzi akurat wtedy, gdy wtyczka zajmuje się tym postem w inny sposób (zadanie kończy
jego czas oczekiwania), webhook odpowiada `503`, a brama
doręcza werdykt ponownie, gdy ten krok jest już zakończony — werdykt ani zgłoszenie nie
przepadają. Tak samo, gdy zgłoszenia nie udało się zapisać — po decyzji człowieka albo
przy werdykcie, który wtyczka właśnie zastosowała (werdykt zostaje zastosowany): webhook
odpowiada `500`, a ponowiona dostawa dodaje zgłoszenie, raz.

## Zgłaszanie błędnych werdyktów

Gdy moderator zdecyduje inaczej niż brama, wtyczka zgłasza jej to jako błędny werdykt. Brama
liczy takie zgłoszenia, żeby mierzyć, jak często się myli.

**Co jest zgłaszane.** Dwie decyzje moderatora działu, w którym jest post:

- **zatwierdzenie albo przywrócenie** postu, który brama zablokowała (`zablokowane` →
  `bezpieczne`);
- **ukrycie** postu, który brama przepuściła — cofnięcie zatwierdzenia, miękkie usunięcie albo
  usunięcie na stałe (`bezpieczne` lub `ocenzurowane` → `zablokowane`).

Liczy się każde miejsce, w którym moderator to robi: kolejka moderacji w panelu moderatora
i w panelu administratora, narzędzia moderacji w wątku i dziale, strona edycji postu. Jedna
decyzja to jedno zgłoszenie: dalsza droga tego samego postu (z usuniętych miękko do usuniętych
na stałe) niczego nie dodaje, a odwrócenie decyzji i ponowne jej podjęcie to nowa decyzja.

**Nie są zgłaszane:** posty bez werdyktu („nieocenione”, po czasie oczekiwania), działania
samej wtyczki i zadań MyBB, decyzje osób, które nie moderują działu, decyzje autora o własnym
poście, posty usuwane razem z kontem autora („Purge Spammer”, usunięcie użytkownika,
czyszczenie postów zbanowanego) albo z działem, ukrycie całego wątku, w którym są też inne
widoczne posty (to decyzja o wątku), zatwierdzenie postu „ocenzurowane” z kolejki, ukrycie
postu dłuższego niż 3000 znaków (brama oceniła tylko początek) ani nic, gdy wtyczka jest
wyłączona. Czego wtyczka nie potrafi rozróżnić — w „Ograniczeniach”.

**Co opuszcza forum bez zgody:** identyfikator postu (`mybb:<numer>`), oznaczenie wersji
werdyktu, etykieta bramy (kwalifikacja i kategoria), etykieta wynikająca z decyzji moderatora
i profil oceny. Żadnego tekstu, żadnych danych autora ani moderatora.

**Co dochodzi za zgodą** („Przekazuj tekst postu do sprawdzenia przez człowieka”, domyślnie
**nie**): tekst postu dokładnie taki, jaki został oceniony (najwyżej 3000 znaków, razem
z tytułem nowego wątku i ankietą). Trafia do bramy, a ona przekazuje go do sprawdzenia przez
człowieka po stronie usługi Minos i sama go nie zachowuje. Tekst może zawierać dane osobowe,
które ktoś w nim wpisał. Tekst postu zmienionego po ocenie nie jest wysyłany (zgłoszenie
idzie bez niego). Zgoda jest sprawdzana w chwili decyzji i jeszcze raz w chwili **wysłania**.
Zanim ją włączysz, uzupełnij informację o prywatności forum.

**Wysyłka i ponawianie.** Zgłoszenia wysyła zadanie MyBB (co 5 minut), nigdy żądanie
moderatora. Odpowiedź `200` kończy sprawę; jeśli brama poda przy tym, że tekst nie został
przyjęty do sprawdzenia (`odrzucone`), dziennik wtyczki i strona ustawień mówią, że tekst
przepadł. Po odpowiedzi `429`, `408`, `5xx` albo jej braku to samo zgłoszenie jest ponawiane po
czasie podanym przez bramę, a bez niego po 1, 2, 4… minutach, najwyżej po godzinie — do 30 dni
od decyzji, potem jest usuwane. Każda inna odmowa to błąd konfiguracji: zgłoszenie nie jest
ponawiane, a administrator widzi komunikat z kodem. Przy wyłączonej wtyczce zgłoszenia
czekają (też do 30 dni).

**Cofnięcie zgody.** Ustawienie „nie” usuwa teksty z czekających zgłoszeń i wysyła do bramy
wycofanie wszystkich przekazanych tekstów (zadanie MyBB, zwykle w kilka minut). Wtyczka ponawia
je — także wyłączona — aż brama je potwierdzi; do tego czasu mówi o nim strona ustawień (przy
zgodzie) i dziennik wtyczki, a po każdej nieudanej próbie komunikat na każdej stronie panelu,
z kodem odpowiedzi. Tekst, na który brama nie odpowiedziała, wtyczka traktuje jak
przekazany. Gdy brama odrzuci wycofanie, wtyczka próbuje dalej co godzinę. Wycofanie
kończy się bez potwierdzenia tylko wtedy, gdy nie ma już na co czekać: gdy brama
jeszcze po 30 dniach od pierwszej takiej odpowiedzi nie zna klucza (`401`, `brak_klucza`) albo
gdy klucza, pod którym przekazano teksty, albo adresu bramy, pod który je wysłano, od 30 dni
nie ma w ustawieniach. Teksty zostają wtedy
u recenzentów do końca ich okresu przechowywania, chyba że operator usługi Minos usunie je
ręcznie; mówi o tym komunikat w panelu, przez następne 30 dni. Zgodę, która zniknęła z pominięciem strony ustawień (np.
przywrócona kopia bazy), wycofuje najbliższy przebieg zadania.

Tekst **jednego** postu wycofuje administrator przyciskiem „Wycofaj tekst ze sprawdzania”
w dzienniku wtyczki (Minos — dziennik, „Zgłoszenia błędnych werdyktów”) — do 30 dni od
decyzji moderatora.

**Zanim klucz zostanie zmieniony albo unieważniony, wycofaj zgodę i poczekaj na
potwierdzenie.** Klucz wycofuje tylko teksty przekazane pod nim, a unieważniony nie wycofa
niczego — teksty zostają wtedy u recenzentów do końca ich okresu przechowywania. Dlatego
strona ustawień nie przyjmie nowego klucza, dopóki teksty przekazane pod obecnym nie są
wycofane — chyba że brama ustawiona w ustawieniach choć raz odpowiedziała (na post,
zgłoszenie albo wycofanie), że obecnego klucza nie zna; wtedy nowy klucz możesz wpisać od razu. Klucz
podmieniony z pominięciem strony ustawień (np. przywrócona kopia bazy) oznacza wycofanie
wszystkiego, co przekazano pod poprzednim, także przy włączonej zgodzie. Wycofanie czeka na
poprzedni klucz najwyżej 30 dni; komunikat w panelu mówi, co zrobić. Wycofanie klucza, pod
którym nie przekazano żadnego tekstu, kończy się razem z jego zmianą albo usunięciem.

**Adres bramy** można zmienić: wtyczka pamięta, pod który adres wysłała każdy tekst, i tam
wysyła jego wycofanie, z tym samym kluczem. Gdy tamten adres nie potwierdza wycofania,
komunikat w panelu podaje go i ostatnią odpowiedź; jeśli już nie działa, o wycofanie trzeba
poprosić operatora usługi Minos. Wtyczka ponawia je tam przez 30 dni od zmiany adresu, a potem
kończy bez potwierdzenia i mówi o tym.

## Powiadomienia subskrybentów

MyBB powiadamia subskrybentów wątku (e-mailem albo prywatną wiadomością, według
subskrypcji) i subskrybentów działu (e-mailem, o nowym wątku) tylko w chwili dodania postu
widocznego od razu; przy zatwierdzeniu postu z kolejki moderacji nie wysyła nic. Dlatego
post, który publikuje wtyczka — po werdykcie `bezpieczne`, ocenzurowany z maską albo bez
oceny w trybie fail-open — wysyła subskrybentom to samo, co MyBB wysłałby dla postu
widocznego od razu, na tych samych zasadach: nie do autora postu, tylko do osób, które
mogą czytać ten dział, tylko do tych, które odwiedziły forum od ostatniego postu w wątku
(dziale) — MyBB nie powiadamia drugi raz przed kolejną wizytą — i w języku odbiorcy.
Fragment w powiadomieniu to tekst opublikowany, czyli przy poście ocenzurowanym tekst
z maską. Powiadomienie wychodzi **jeden raz**: werdykt, który przyjdzie po publikacji bez
oceny (fail-open), nie wysyła go ponownie, a post zatrzymany w kolejce (zablokowany,
ocenzurowany zostawiony w kolejce, bez oceny przy fail-closed) nie wysyła nic. Post
zatwierdzony ręcznie przez moderatora wtyczka zostawia MyBB (bez powiadomień). Ustawienie
„Powiadamiaj subskrybentów o postach opublikowanych przez wtyczkę” (domyślnie tak) wyłącza
to zachowanie, np. gdy inna wtyczka już wysyła takie powiadomienia.

## Tryb awaryjny: fail-open czy fail-closed

Wtyczka nigdy nie zgaduje werdyktu. Tryb awaryjny rozstrzyga, co zrobić z postem, gdy
werdyktu nie ma:
- brama odpowiedziała `nieocenione` (nie zdążyła ocenić albo nie rozpoznała odpowiedzi);
- werdykt nie nadszedł w czasie oczekiwania;
- brama odmówiła przyjęcia postu do chwili, która wypada po końcu jego czasu oczekiwania
  (np. wyczerpany dobowy limit klucza albo przeciążenie) — tryb awaryjny od razu;
- brama odrzuciła wysyłkę z powodu błędu konfiguracji (np. zły klucz, profil spoza listy
  klucza, brak zapisanego webhooka) — kod błędu pojawia się w panelu administratora;
- wtyczka jest włączona, ale jej ustawienia są niekompletne (brak klucza albo sekretu,
  adres bramy bez `https://`, nieznany profil) — nic nie jest wysyłane;
- post nie ma tekstu do oceny — także nowy wątek albo odpowiedź z własnym tematem, jeśli
  ich treść nie ma tekstu: sam tytuł nie jest tekstem do oceny i nie jest wysyłany. Tekstu
  do oceny nie ma też post, którego czytelnik widzi tylko obrazek (`[img]`, a na forum
  z HTML `<img>` — nawet z opisem `alt` albo `title`), film osadzony przez MyBB,
  załącznik albo link bez widocznego opisu (`[url=ADRES] [/url]`, link wokół obrazka),
  także gdy obok są tylko znaki niewidoczne (np. spacja o zerowej szerokości, miękki
  dywiz):
  brama nie ocenia obrazów, a adres, którego czytelnik nie widzi, nie jest treścią postu.
  Goły adres widoczny dla czytelnika (`https://…`) jest tekstem i jest wysyłany. Pytanie
  i opcje ankiety są tekstem, więc wątek z ankietą i pustą treścią jest wysyłany z tytułem
  i ankietą;
- nie udało się odczytać tekstu postu (np. treść tak zbudowana, że przetwarzanie wyrażeń
  regularnych przerywa się z błędem) — wtyczka nie wysyła wtedy niczego, nawet samego
  tytułu wątku, a w dzienniku zapisuje zdarzenie z numerem postu. Bardzo długi cytat albo
  lista (np. 60 000 znaków) są odczytywane drugi raz bez kompilacji JIT wyrażeń
  regularnych; na serwerze, który blokuje funkcję PHP `ini_set` (`disable_functions`),
  ten drugi odczyt jest niemożliwy i taki post też trafia tutaj;
- post był dłuższy niż 3000 znaków, a brama uznała jego początek za bezpieczny.

**fail-closed** (domyślnie) zostawia taki post w kolejce moderacji dla człowieka. Jeśli
wtyczka wstrzymała go dlatego, że werdykt nie nadszedł w czasie oczekiwania, a werdykt
przyjdzie później, wtyczka stosuje go tak, jakby przyszedł na czas (np. `bezpieczne`
publikuje post) — o ile post wciąż czeka w kolejce: jeśli moderator w tym czasie go
zatwierdził albo usunął, decyzja człowieka jest ostateczna, a poprawka (autora albo
moderatora) wysyła post do oceny jeszcze raz (werdykt o wcześniejszej wersji jest pomijany).
**fail-open** publikuje go bez oceny — a jeśli werdykt przyjdzie później, wtyczka nadal go
zastosuje, dopóki nikt nie ruszył postu: `zablokowane` odsyła post z powrotem do kolejki
moderacji, `ocenzurowane` postępuje według ustawienia „Post ocenzurowany”. Jeśli w tym czasie
moderator zdecydował o poście albo post został edytowany, decyzja człowieka jest ostateczna.

Które odpowiedzi bramy są ponawiane: `429` (limity klucza, wspólny limit bramy, pełna
kolejka), `503` i każde inne `5xx`, `408` oraz brak odpowiedzi (błąd połączenia, przekroczony
czas), a także każde `2xx` inne niż `202` — nawet z treścią podobną do przyjęcia: pod adresem
bramy odpowiada wtedy coś innego niż brama (np. strona dostawcy hostingu albo serwer
pośredniczący), więc post nie został przyjęty; panel administratora pokazuje wtedy kod tej
odpowiedzi i prosi o sprawdzenie adresu bramy, aż do pierwszej przyjętej wysyłki. Przyjęciem
jest wyłącznie `202`, i to tylko dla postów, które brama wymieniła w odpowiedzi (`przyjete`);
post, którego tam nie ma, wtyczka wysyła ponownie. Każda inna odpowiedź — pozostałe `4xx`
i przekierowanie — to błąd konfiguracji: tryb awaryjny od razu i komunikat z kodem w panelu
administratora.

Odpowiedź `503` z kodem `klucz_odtwarzany`, `magazyn_kluczy_nieuzgodniony` albo
`magazyn_niedostepny` (magazyn kluczy bramy jest chwilowo niedostępny) to też tylko przerwa:
klucz nie jest unieważniony i zostaje w ustawieniach, nie trzeba go zmieniać. Post czeka, a
zadanie wysyła go ponownie z tym samym kluczem po czasie wskazanym przez bramę. Dziennik
wtyczki pokazuje „Ponowienie wysyłki” z tym kodem.

Gdy brama jest chwilowo przeciążona albo niedostępna (lub nie ma połączenia, połączenie
przekroczyło czas — `408` — albo pod jej adresem odpowiada coś innego), post czeka: zadanie
ponawia wysyłkę po czasie
wskazanym przez bramę albo po coraz dłuższej przerwie (od 1 minuty do 1 godziny). Jeśli do końca czasu oczekiwania się nie uda — tryb awaryjny.
Taka odmowa wstrzymuje wszystkie wysyłki forum do chwili wskazanej przez bramę (bez
wskazania — na minutę): w tym czasie wtyczka nie wysyła nowych postów (autor nie czeka na
bramę, post czeka na zadanie), a zadanie nie wysyła ponowień. Zadanie przerywa przebieg
na pierwszej paczce, której brama nie przyjęła.
Gdy czas wskazany przez bramę kończy się dopiero po czasie oczekiwania postu (np. po
wyczerpaniu dobowego limitu klucza brama odmawia do końca doby), post od razu dostaje tryb
awaryjny, bez czekania. Przy wyczerpanym dobowym limicie i przy przeciążeniu bramy każda
strona panelu administratora pokazuje, do której godziny brama nie przyjmuje postów;
komunikat znika po pierwszej przyjętej wysyłce albo po tej godzinie. Do tej godziny
wtyczka nie wysyła postów: nowy post, którego czas oczekiwania skończy się wcześniej, od
razu dostaje tryb awaryjny.

Gdy obsługa jednego postu kończy się błędem (np. wyjątkiem innej wtyczki podpiętej pod
moderację MyBB), pozostałe posty są obsługiwane normalnie. Webhook odpowiada wtedy błędem
`500`, więc brama doręcza werdykt ponownie, a zadanie próbuje znowu przy następnym
przebiegu. Po trzech nieudanych próbach wtyczka nie robi już nic z postem: zostaje on dla
człowieka z uwagą „błąd przy stosowaniu werdyktu (3 próby)”. Dziennik zapisuje krok i
numer postu — nigdy treść błędu.

## Panel administratora

- **Komunikat na każdej stronie panelu**, gdy wtyczka jest włączona, ale nie może działać
  (czego brakuje), gdy brama odrzuciła ostatnią wysyłkę z powodu błędu konfiguracji
  (kod błędu i czas), gdy pod adresem bramy odpowiedziało coś innego niż brama (`2xx` inne
  niż `202` — kod i czas) albo gdy brama nie przyjmuje postów do określonej godziny
  (wyczerpany dobowy limit klucza, przeciążenie — kod i godzina). Znika po pierwszej udanej
  wysyłce.
  Także gdy webhook odrzuca doręczenia z nieprawidłowym podpisem: ile ich było od
  ostatniego przyjętego doręczenia, kiedy przyszło ostatnie i na co wskazuje powód — zły
  sekret webhooka, zegar serwera przesunięty o ponad 5 minut albo nagłówek podpisu, który
  nie pochodzi od bramy. Dzięki temu literówkę w sekrecie widać bez zaglądania do logów
  serwera (brama dostaje tylko odpowiedź `401`, bez powodu). Ten komunikat znika po
  pierwszym doręczeniu z poprawnym podpisem albo po zapisaniu nowego sekretu.
  Także przy wyłączonej wtyczce, gdy jej dezaktywacja albo odinstalowanie zostało przerwane w
  połowie (np. serwer zakończył stronę po limicie czasu): MyBB uważa ją wtedy za aktywną, ale
  jej zadanie już nie działa. Dezaktywuj ją jeszcze raz, a jeśli ma działać dalej, potem
  aktywuj.
- **Narzędzia i konserwacja → Dzienniki → Minos — dziennik**: stan konfiguracji, adres
  webhooka, posty wymagające uwagi (zatrzymane w kolejce, czekające na werdykt, opublikowane
  bez oceny w trybie fail-open, opublikowane z maską bramy i rozstrzygnięte przez człowieka
  przed werdyktem; przy poście
  ocenzurowanym zatrzymanym w kolejce — tekst zamaskowany przez bramę), osobna lista postów
  z sygnałem „wsparcie” (niezależnie od tego, co stało się z postem) oraz dziennik
  zdarzeń. Każda z tych tabel pokazuje 50 najnowszych wierszy, więc inne posty nie
  wypierają z listy postów z sygnałem wsparcia. Dziennik zawiera wyłącznie kody
  i numery postów — nigdy treść, klucz ani sekret. Wpisy starsze niż 30 dni są usuwane.
- **Zgłoszenia błędnych werdyktów** (na tej samej stronie): werdykt bramy, decyzja moderatora,
  co stało się ze zgłoszeniem i czy tekst jest u recenzentów, z przyciskiem jego wycofania.
  Komunikat na każdej stronie panelu, także przy wyłączonej wtyczce, mówi o zgłoszeniu
  odrzuconym przez bramę, o wycofaniu zgody, którego brama nie potwierdziła, i o kluczu, którego nie
  zmieniono.
- **Werdykty z ostatnich 7 dni** (na tej samej stronie): mediana (P50) i 95. percentyl (P95)
  czasu od przyjęcia postu przez bramę (odpowiedź `202`) do doręczenia werdyktu oraz liczba
  werdyktów `bezpieczne`, `ocenzurowane`, `zablokowane` i `nieocenione` — takich, jakie
  wydała brama, niezależnie od tego, co wtyczka potem zrobiła z postem (np. tryb awaryjny
  dla postu dłuższego niż 3000 znaków). Czas jest liczony tylko z werdyktów, przy których
  wtyczka zapisała chwilę przyjęcia (werdykt potrafi wyprzedzić odpowiedź `202`). Liczby
  pochodzą z tabeli wtyczki: bez treści postów i bez zapytań do bramy.
- **Jak długo wtyczka przechowuje dane postu**: wiersz rozstrzygniętego postu — z werdyktem,
  kategoriami, oryginałem opublikowanego postu ocenzurowanego i zamaskowaną wersją postu
  ocenzurowanego, który został w kolejce — jest usuwany 30 dni po rozstrzygnięciu. Sam
  wysłany tekst nie jest przechowywany (tylko jego skrót SHA-256). Opublikowana zamaskowana
  wersja jest treścią postu i zostaje razem z nim. Zgłoszenie błędnego werdyktu (numer postu,
  etykiety, profil, oznaczenie wersji; bez danych autora i moderatora) jest usuwane 30 dni po
  decyzji, a tekst postu jest w nim tylko przy włączonej zgodzie i tylko do odpowiedzi bramy.
  Wycofania zgody zostają do potwierdzenia przez bramę i 30 dni po nim, a informacja, że pod
  danym kluczem przekazano teksty (czas, adres bramy i skrót klucza, nigdy sam klucz ani tekst) — do
  potwierdzonego albo zakończonego wycofania, także ponad 30 dni. Tekst już przekazany do sprawdzenia przechowuje usługa Minos według
  własnych zasad, nie wtyczka. Po tych 30 dniach z pracy wtyczki
  zostają w rejestrach MyBB tylko **zgłoszenia z sygnałem „wsparcie”** w panelu moderatora
  (Zgłoszona zawartość): numer postu, jego wątku i forum, chwila i komentarz wtyczki
  z werdyktem — bez treści postu. Wtyczka ich nie usuwa; podlegają zasadom forum, jak
  każde zgłoszenie, i usuwa je administrator albo moderator. Poza tym nic: zatwierdzenia,
  przywrócenia do kolejki i miękkie usunięcia, które wykonuje wtyczka, nie trafiają do
  dziennika moderatorów (MyBB zapisuje tam działania wykonane na stronach moderatorów, nie
  wywołania, których używa wtyczka), MyBB 1.8 nie prowadzi historii edycji (zamaskowany
  tekst zastępuje treść postu bez śladu), a dziennik zadań MyBB dostaje z każdego przebiegu
  tylko dwie liczby. Informacja o prywatności forum powinna wymienić te zgłoszenia.

## Ograniczenia

- Ocenianych jest tylko pierwsze 3000 znaków postu.
- Temat odpowiedzi jest oceniany tylko wtedy, gdy autor go zmienił — domyślne „RE: <tytuł
  wątku>” (a w odpowiedzi na konkretny post: „RE: <temat tego postu>”) nie mówi nic nowego;
  tytuł nowego wątku — zawsze. Czy temat odpowiedzi idzie do oceny, wtyczka ustala przy
  pierwszej wysyłce; późniejsza zmiana tytułu wątku tego nie zmienia, a poprawka tematu
  wysyła odpowiedź jeszcze raz.
- Ankieta jest oceniana razem z pierwszym postem wątku tylko wtedy, gdy powstała, kiedy wątek
  czekał na werdykt albo stał w kolejce bez oceny (np. z pustą treścią). MyBB pozwala dodać ankietę do wątku z kolejki moderacji tylko
  moderatorom (formularz ankiety odmawia autorowi), więc autor dodaje ją zwykle po publikacji
  wątku — takiej ankiety wtyczka nie ocenia, tak jak poprawek opublikowanych postów. Ankietę
  zmieniają w MyBB tylko moderatorzy: wątek czekający na werdykt jest po takiej zmianie
  oceniany jeszcze raz, jak po każdej poprawce.
- Edycje opublikowanych postów nie są ponownie oceniane (poza zakresem tej wersji).
- Powiadomienia subskrybentów o poście zatwierdzonym przez moderatora z kolejki MyBB
  wysyła MyBB — czyli żadne (tak działa MyBB przy każdej ręcznej moderacji); wtyczka wysyła
  je tylko dla postów, które sama publikuje (niżej, „Powiadomienia subskrybentów”).
- Powiadomienia subskrybentów o poście, który wtyczka publikuje po werdykcie, są
  przygotowywane w trakcie odpowiedzi na webhook bramy (po jednym wpisie w kolejce poczty
  albo jednej prywatnej wiadomości na odbiorcę). Przy wątku albo dziale z bardzo wieloma
  subskrybentami odpowiedź dla bramy trwa przez to dłużej.
- Emotikona (np. `:)`) jest tekstem: MyBB pokazuje ją jako obrazek, ale wtyczka wysyła do
  oceny znaki wpisane przez autora — post z samą emotikoną jest oceniany, a nie trafia
  w tryb awaryjny.
- Opcjonalna reguła ponownego wysłania postów opublikowanych bez oceny po odnowieniu limitu
  bramy (F5d) nie jest wdrożona (reguła jest opcjonalna): taki post zostaje opublikowany bez
  oceny — widać go na liście w dzienniku wtyczki — i nie jest wysyłany ponownie.
- Zgłoszenie z sygnałem „wsparcie” widać w panelu moderatora (Zgłoszona zawartość) i w
  powiadomieniu MyBB o nieprzeczytanych zgłoszeniach; wtyczka nie wysyła go moderatorom
  e-mailem ani prywatną wiadomością, nawet gdy forum tak ustawiło powiadamianie
  o zgłoszeniach (ustawienie MyBB `reportmethod`) — to robi tylko formularz zgłoszenia MyBB.
- Zgłaszanie błędnych werdyktów — czego MyBB nie mówi wtyczce:
  - dlaczego moderator ukrył post: ukryty z innego powodu niż jego treść (np. na prośbę autora,
    nie na temat) też zostanie zgłoszony, podobnie jak zmiana, którą w żądaniu moderatora robi
    inna wtyczka;
  - że post poprawiono, zanim moderator o nim zdecydował: zgłoszenie idzie (bez tekstu), choć
    moderator zatwierdził już inną treść;
  - czy przy ukryciu wątku z odpowiedziami chodziło o pierwszy post: takiej decyzji wtyczka nie
    zgłasza;
  - kto zlecił opóźnioną moderację („Delayed Moderation”): wykonuje ją zadanie MyBB bez
    użytkownika, więc nie jest zgłaszana;
  - jaki wątek był wcześniej: wątek usunięty miękko przez autora, a potem jeszcze raz ukryty
    przez moderatora, jest zgłaszany jak decyzja moderatora.
- Klucz i sekret są przechowywane jak inne ustawienia MyBB: w bazie danych i w pliku
  `inc/settings.php`, jawnym tekstem. Panel administratora pokazuje tylko ich początek
  (a strony „Edytuj ustawienie” MyBB dla nich nie otwiera), ale zobaczy je każdy, kto ma
  dostęp do bazy, jej kopii zapasowych albo do plików forum.
- Gdy wtyczka jest dezaktywowana albo wyłączona („Włączona = nie”), webhook odpowiada
  `404` i nie stosuje werdyktów, a zadanie nie stosuje trybu awaryjnego ani nie ponawia
  wysyłki; posty już zatrzymane zostają w kolejce moderacji dla ludzi. Brama ponawia
  doręczenie werdyktu do chwili krótko przed upływem 15 minut od przyjęcia postu (przy
  domyślnych ustawieniach bramy około 12 minut), potem go porzuca. Po ponownym
  włączeniu (albo aktywacji) pierwszy przebieg zadania wysyła jeszcze raz posty, które
  wciąż czekały na werdykt, z nowym czasem oczekiwania — zamiast hurtem stosować do nich
  tryb awaryjny.

## Odinstalowanie

**Konfiguracja → Wtyczki → Odinstaluj** usuwa ustawienia i zadanie. Panel zapyta, czy
usunąć także tabele wtyczki (historię ocen i oryginały ocenzurowanych postów); „Nie”
zostawia je w bazie — ponowna instalacja z nich skorzysta. Potem usuń pliki wymienione
w instrukcji instalacji.

**Przed odinstalowaniem** ustaw „Przekazuj tekst postu do sprawdzenia przez człowieka” na „nie”
(jeśli zgoda była włączona) i poczekaj, aż przy tym ustawieniu zniknie informacja o czekającym
wycofaniu. Samo odinstalowanie też próbuje wycofać wszystko, także przy wyłączonej zgodzie (gdy
ustawiony jest klucz): wysyła jedno zapytanie, zanim
cokolwiek usunie, i czeka na odpowiedź **najwyżej 10 sekund** (jeśli zmieniano adres bramy —
po jednym zapytaniu pod obecny adres i pod każdy inny, do którego wysłano teksty; razem
najwyżej trzy). Nie blokuje to
odinstalowania — jeśli brama nie potwierdzi, mówi o tym komunikat MyBB o odinstalowaniu, a
przekazane teksty zostają u recenzentów do końca ich okresu przechowywania. Wtyczka już
wycofania nie ponowi (chyba że zostawisz tabele i zainstalujesz ją ponownie z tym samym
kluczem): poproś operatora usługi Minos o wycofanie zgłoszeń klucza, zanim klucz zostanie
unieważniony.

**Dezaktywacja** wyłącza zadanie, więc jeśli zgoda jest włączona albo jakiś tekst przekazano,
wtyczka wycofuje przy niej wszystko tak samo i z tym samym limitem czasu. Wycofanie,
którego brama nie potwierdzi, zostaje zapisane do ponownej aktywacji, a komunikat MyBB
o dezaktywacji mówi, co zrobić.

## Licencja

GPL-2.0 (plik `LICENSE`). Dołączona biblioteka `minos-moderation/client-php` jest na
licencji MIT.
