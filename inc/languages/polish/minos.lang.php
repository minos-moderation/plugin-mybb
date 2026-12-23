<?php

/*
 * Minos — moderacja postów: the plugin's texts, in Polish.
 *
 * `inc/languages/english/minos.lang.php` is a byte-for-byte copy ON PURPOSE: MyBB loads a
 * language file from the forum's language pack and falls back to `english/` when the pack
 * has none, so a forum whose pack is not named `polish` (or an English board run for Polish
 * users) would otherwise get no texts. The plugin serves Polish forums — the gateway
 * assesses Polish — so both copies are Polish. `tests/Plugin/LanguageTest.php` keeps them
 * equal. `{1}`, `{2}` are MyBB's placeholders.
 */

$l['minos_name'] = 'Minos — moderacja postów';
$l['minos_description'] = 'Wysyła nowe posty do bramy Wergiliusza i stosuje werdykt, który brama odsyła podpisanym webhookiem. Adres webhooka do zgłoszenia razem z kluczem: <code>{1}</code>';

$l['minos_group_title'] = 'Minos — moderacja postów';
$l['minos_group_desc'] = 'Moderacja nowych postów przez bramę Wergiliusza. Adres webhooka do zgłoszenia razem z kluczem: {1}';

$l['minos_setting_enabled'] = 'Włączona';
$l['minos_setting_enabled_desc'] = 'Wyłączona wtyczka nic nie robi: nie zatrzymuje nowych postów, nie stosuje werdyktów ani trybu awaryjnego. Posty już zatrzymane zostają w kolejce moderacji dla ludzi, a werdykty doręczone w tym czasie przepadają. Wyjątek: wycofanie zgody na przekazywanie tekstów postów wtyczka kończy także wyłączona.';
$l['minos_setting_gateway_url'] = 'Adres bramy';
$l['minos_setting_gateway_url_desc'] = 'Adres bramy Wergiliusza. Musi zaczynać się od https:// (http:// tylko dla atrapy bramy uruchomionej na tym samym komputerze).';
$l['minos_setting_api_key'] = 'Klucz API';
$l['minos_setting_api_key_desc'] = 'Klucz B2B (wgb2b_…) wydany dla tego forum. Po zapisaniu pokazujemy tylko jego początek. Klucza, pod którym przekazano teksty postów do sprawdzenia przez człowieka, nie da się zmienić przed ich wycofaniem.';
$l['minos_setting_webhook_secret'] = 'Sekret webhooka';
$l['minos_setting_webhook_secret_desc'] = 'Sekret wydrukowany raz, przy wydaniu klucza. Służy do sprawdzania podpisu każdego werdyktu. Po zapisaniu pokazujemy tylko jego początek.';
$l['minos_setting_profile'] = 'Profil oceny';
$l['minos_setting_profile_desc'] = 'Profil, według którego brama ocenia posty. Musi być na liście profili klucza.';
$l['minos_setting_profile_forum_adult'] = 'forum_adult — forum dla dorosłych';
$l['minos_setting_profile_forum_teen'] = 'forum_teen — forum dla dzieci i młodzieży';
$l['minos_setting_failure_mode'] = 'Tryb awaryjny';
$l['minos_setting_failure_mode_desc'] = 'Co zrobić z postem, gdy brama go nie oceniła (nieocenione), gdy werdykt nie nadszedł w czasie oczekiwania, gdy brama odrzuciła wysyłkę z powodu błędu konfiguracji albo gdy wtyczce nie udało się odczytać tekstu postu.';
$l['minos_setting_failure_mode_fail_closed'] = 'Zostaw w kolejce moderacji (fail-closed)';
$l['minos_setting_failure_mode_fail_open'] = 'Opublikuj bez oceny (fail-open)';
$l['minos_setting_timeout'] = 'Czas oczekiwania na werdykt (minuty)';
$l['minos_setting_timeout_desc'] = 'Po tylu minutach post bez werdyktu dostaje tryb awaryjny. Najmniej 20 (tyle też domyślnie): brama próbuje doręczyć werdykt do chwili krótko przed upływem 15 minut od przyjęcia postu (przy domyślnych ustawieniach bramy około 12 minut), a reszta to zapas. Werdykt, który przyjdzie po opublikowaniu postu w trybie fail-open, jest i tak stosowany, dopóki nikt nie ruszył postu.';
$l['minos_setting_censored'] = 'Post ocenzurowany';
$l['minos_setting_censored_desc'] = 'Co zrobić z postem, w którym brama zamaskowała fragmenty (ocenzurowane). Opublikowany może zostać tylko post bez formatowania i bez nadmiarowych białych znaków; oryginał zostaje w tabeli wtyczki. Post z formatowaniem (MyCode, cytat, link), z nadmiarowymi białymi znakami (podwójne spacje, tabulatory, twarde spacje, kilka pustych wierszy z rzędu), dłuższy niż 3000 znaków albo z zamaskowanym tytułem wątku, tematem odpowiedzi lub ankietą zawsze zostaje w kolejce, a zamaskowany tekst widać w dzienniku Minosa.';
$l['minos_setting_censored_publish'] = 'Opublikuj zamaskowany tekst';
$l['minos_setting_censored_queue'] = 'Zostaw w kolejce moderacji';
$l['minos_setting_blocked'] = 'Post zablokowany';
$l['minos_setting_blocked_desc'] = 'Co zrobić z postem, który brama zablokowała (zablokowane).';
$l['minos_setting_blocked_queue'] = 'Zostaw w kolejce moderacji';
$l['minos_setting_blocked_soft_delete'] = 'Usuń (miękko — moderator może przywrócić)';
$l['minos_setting_notify_subscribers'] = 'Powiadamiaj subskrybentów o postach opublikowanych przez wtyczkę';
$l['minos_setting_notify_subscribers_desc'] = 'MyBB powiadamia subskrybentów wątku i działu (e-mailem albo prywatną wiadomością) tylko o poście widocznym od razu, a przy zatwierdzeniu z kolejki moderacji nie wysyła nic. Gdy to ustawienie jest włączone, wtyczka po opublikowaniu postu (werdykt bezpieczne, post ocenzurowany opublikowany z maską, tryb awaryjny fail-open) wysyła subskrybentom to samo, co MyBB wysłałby dla postu widocznego od razu — jeden raz: spóźniony werdykt nie wysyła powiadomień ponownie, a zatwierdzenie przez moderatora zostaje takie jak w MyBB. Wyłącz, jeśli inna wtyczka już wysyła takie powiadomienia.';
$l['minos_setting_forums'] = 'Fora';
$l['minos_setting_forums_desc'] = 'Fora, w których wtyczka moderuje nowe posty i wątki.';
$l['minos_setting_skip_moderators'] = 'Pomijaj moderatorów';
$l['minos_setting_skip_moderators_desc'] = 'Posty moderatorów, supermoderatorów i administratorów trafiają na forum bez oceny.';
$l['minos_setting_report_consent'] = 'Przekazuj tekst postu do sprawdzenia przez człowieka';
$l['minos_setting_report_consent_desc'] = 'Domyślnie „nie”. Gdy moderator zatwierdzi albo przywróci post, który brama zablokowała, albo ukryje lub usunie post, który brama przepuściła, wtyczka zgłasza to bramie jako błędny werdykt. Bez tej zgody zgłoszenie zawiera tylko numer postu (mybb:NUMER), oznaczenie wersji werdyktu, etykietę bramy, etykietę wynikającą z decyzji moderatora i profil oceny. Po ustawieniu „tak” do zgłoszenia dołączany jest TEKST POSTU w takiej postaci, w jakiej został oceniony (najwyżej 3000 znaków, razem z tytułem wątku i ankietą): trafia do bramy Wergiliusza (adres powyżej), a ta przekazuje go do sprawdzenia przez człowieka po stronie usługi Minos i sama go nie zachowuje. Dane konta autora i moderatora nie są dołączane, ale tekst może zawierać dane osobowe, które ktoś w nim wpisał, więc najpierw uzupełnij informację o prywatności forum. Ustawienie „nie” cofa zgodę: wtyczka usuwa teksty z czekających zgłoszeń i wysyła do bramy wycofanie wszystkich przekazanych tekstów, ponawiając je aż do potwierdzenia, także gdy jest wyłączona. Zrób to, zanim klucz API zostanie zmieniony albo unieważniony: inny lub unieważniony klucz niczego nie wycofa.';

$l['minos_secret_saved'] = 'Zapisano: <code>{1}</code>. Zostaw pole puste, aby tego nie zmieniać.';
$l['minos_secret_missing'] = 'Nic nie zapisano.';
$l['minos_secret_clear'] = 'Usuń zapisaną wartość';
$l['minos_secret_inactive'] = 'Aktywuj wtyczkę, aby zmienić tę wartość — przy nieaktywnej wtyczce wpisana wartość nie zostałaby zapisana.';
$l['minos_webhook_url_hint'] = 'Adres webhooka do zgłoszenia razem z kluczem: <code>{1}</code>';

$l['minos_task_title'] = 'Minos — moderacja postów';
$l['minos_task_desc'] = 'Ponawia wysyłkę postów do bramy i stosuje tryb awaryjny do postów, dla których werdykt nie nadszedł. Wysyła też zgłoszenia błędnych werdyktów i wycofania zgody na przekazywanie tekstów.';
$l['minos_task_ran'] = 'Minos: tryb awaryjny dla postów bez werdyktu: {1}; ponownie wysłane posty: {2}.';

$l['minos_uninstall_title'] = 'Odinstaluj wtyczkę Minos';
$l['minos_uninstall_question'] = 'Czy usunąć także tabele wtyczki (historię ocen i oryginały ocenzurowanych postów)? „Nie” zostawia je w bazie. Wcześniej wtyczka wyśle do bramy wycofanie zgody na przekazywanie tekstów postów do sprawdzenia przez człowieka i poczeka na odpowiedź najwyżej 10 sekund (jeśli zmieniano adres bramy — pod każdym z adresów, najwyżej trzech); odpowiedź nie wstrzymuje odinstalowania.';
$l['minos_uninstall_not_withdrawn'] = 'UWAGA: brama nie potwierdziła wycofania zgody na przekazywanie tekstów postów do sprawdzenia przez człowieka, a odinstalowana wtyczka już go nie ponowi. Teksty przekazane wcześniej ze zgłoszeniami błędnych werdyktów (jeśli jakieś przekazano) mogą pozostać u recenzentów do końca ich okresu przechowywania. Zanim klucz API zostanie unieważniony, poproś operatora usługi Minos o wycofanie wszystkich zgłoszeń tego klucza.';
$l['minos_deactivate_not_withdrawn'] = 'UWAGA: brama nie potwierdziła wycofania zgody na przekazywanie tekstów postów do sprawdzenia przez człowieka, a przy nieaktywnej wtyczce nikt go nie ponawia. Teksty przekazane wcześniej ze zgłoszeniami błędnych werdyktów (jeśli jakieś przekazano) mogą nadal być u recenzentów. Aktywuj wtyczkę ponownie, aby dokończyła wycofanie, albo poproś operatora usługi Minos o wycofanie zgłoszeń tego klucza. Do tego czasu nie unieważniaj klucza API.';

$l['minos_notice_leaving'] = 'Dezaktywacja albo odinstalowanie wtyczki Minos, rozpoczęte {1}, nie dobiegło końca: MyBB nadal uważa wtyczkę za aktywną, ale jej zadanie jest wyłączone. Nowe posty wciąż trafiają do kolejki moderacji, a wtyczka nie ponawia ich wysyłki, nie stosuje trybu awaryjnego i nie wysyła zgłoszeń ani wycofania zgody na przekazywanie tekstów postów. Wejdź w Konfiguracja → Wtyczki i dezaktywuj wtyczkę jeszcze raz (przy okazji ponowi ona wycofanie). Jeśli ma dalej działać, aktywuj ją potem ponownie.';
$l['minos_notice_problems'] = 'Minos nie może wysyłać postów do oceny: {1}. Do czasu uzupełnienia ustawień każdy nowy post dostaje tryb awaryjny. Uzupełnij ustawienia w grupie „Minos — moderacja postów”.';
$l['minos_problem_gateway_url'] = 'adres bramy musi zaczynać się od https://';
$l['minos_problem_api_key'] = 'brak klucza API albo ma on zły format (wgb2b_…)';
$l['minos_problem_webhook_secret'] = 'brak sekretu webhooka albo ma on zły format (16–256 widocznych znaków ASCII, bez spacji)';
$l['minos_problem_profile'] = 'nieznany profil oceny';
$l['minos_notice_daily_limit'] = 'Brama nie przyjmuje postów z tego forum do {1}: wyczerpany dobowy limit klucza (kod: {2}). Do tego czasu nowe posty dostają tryb awaryjny.';
$l['minos_notice_overloaded'] = 'Brama jest przeciążona i nie przyjmuje postów do {1} (kod: {2}). Posty, których czas oczekiwania minie wcześniej, dostają tryb awaryjny.';
$l['minos_notice_config_error'] = 'Brama odrzuciła wysyłkę postów (kod: {1}, {2}). Takie posty dostają tryb awaryjny. Sprawdź klucz, profil oceny i adres webhooka zgłoszony dla klucza.';
$l['minos_notice_foreign'] = 'Pod adresem bramy odpowiada coś innego niż brama: ostatnia wysyłka dostała kod {1} ({2}) zamiast przyjęcia 202 (np. strona dostawcy hostingu, serwer pośredniczący albo zły adres). Wtyczka ponawia wysyłkę, a posty, których czas oczekiwania minie, dostają tryb awaryjny. Sprawdź adres bramy w ustawieniach. Komunikat znika po pierwszej przyjętej wysyłce.';
$l['minos_notice_signature'] = 'Webhook odrzucił doręczenia z nieprawidłowym podpisem (od ostatniego przyjętego doręczenia: {1}, ostatnie: {2}). {3} Dopóki podpis się nie zgadza, werdykty bramy nie są stosowane, a posty bez werdyktu po czasie oczekiwania dostają tryb awaryjny. Brama dostaje zawsze odpowiedź 401, bez powodu. Komunikat znika po pierwszym doręczeniu z poprawnym podpisem albo po zapisaniu nowego sekretu. Odrzucone doręczenia mógł też wysłać ktoś inny niż brama, kto zna adres webhooka.';
$l['minos_signature_mismatch'] = 'Podpis nie pasuje do sekretu webhooka zapisanego w ustawieniach: sprawdź, czy wpisany sekret jest dokładnie tym, który operator bramy podał razem z kluczem.';
$l['minos_signature_stale'] = 'Czas podpisu różni się od zegara serwera forum o ponad 5 minut: sprawdź zegar serwera (synchronizację czasu, np. NTP).';
$l['minos_signature_malformed'] = 'Doręczenie nie miało poprawnego nagłówka podpisu X-Wergiliusz-Podpis: nie pochodzi od bramy albo serwer pośredniczący przed forum usunął lub zmienił ten nagłówek.';
$l['minos_notice_report_refused'] = 'Brama odrzuciła zgłoszenie błędnego werdyktu (kod: {1}, {2}) i nie będzie ono ponawiane. Sprawdź klucz, profil oceny i adres bramy. Komunikat znika po pierwszym przyjętym zgłoszeniu.';
$l['minos_notice_withdraw_refused'] = 'Brama odrzuciła wycofanie zgody na przekazywanie tekstów postów (kod: {1}), więc przekazane teksty nadal są u recenzentów. Wtyczka ponawia wycofanie co godzinę: popraw klucz albo adres bramy w ustawieniach lub poproś operatora usługi Minos o wycofanie zgłoszeń.';
$l['minos_notice_withdraw_other_key'] = 'Wycofanie zgody na przekazywanie tekstów postów czeka na klucz API, pod którym je przekazano (kod: inny_klucz) — inny klucz ich nie wycofa. Przywróć poprzedni klucz w ustawieniach w ciągu 30 dni od jego zmiany (potem wtyczka zakończy wycofanie bez potwierdzenia) albo poproś operatora usługi Minos o wycofanie zgłoszeń tamtego klucza.';
$l['minos_notice_not_activated'] = 'Pliki wtyczki Minos zmieniono bez jej ponownej aktywacji, więc wtyczka najwyżej zatrzymuje nowe posty w kolejce moderacji: niczego nie wysyła, nie stosuje werdyktów i nie ponawia wycofania zgody. Dezaktywuj ją i aktywuj ponownie. Posty zatrzymane do tego czasu zatwierdź albo usuń ręcznie.';
$l['minos_notice_withdraw_other_gateway'] = 'Wycofanie zgody na przekazywanie tekstów postów czeka na potwierdzenie pod poprzednim adresem bramy, {1}, bo tam je przekazano (ostatnia odpowiedź: {2}). Wtyczka ponawia je pod tamtym adresem przez 30 dni od jego zmiany, a potem je kończy. Jeśli tamten adres już nie działa, poproś operatora usługi Minos o wycofanie zgłoszeń klucza API; do końca ponowień nie unieważniaj klucza.';
$l['minos_notice_withdraw_waiting'] = 'Brama nie potwierdziła jeszcze wycofania zgody na przekazywanie tekstów postów (kod: {1}), więc przekazane teksty mogą nadal być u recenzentów. Wtyczka ponawia wycofanie sama, także gdy jest wyłączona. Do czasu potwierdzenia nie unieważniaj klucza API i nie odinstalowuj wtyczki. Jeśli ten komunikat nie zniknie przez dobę, poproś operatora usługi Minos o wycofanie zgłoszeń.';
$l['minos_notice_withdraw_ended'] = 'Wycofanie zgody na przekazywanie tekstów postów zakończyło się bez potwierdzenia ({1}, kod: {2}): {3}. Te teksty zostają u recenzentów do końca ich okresu przechowywania, chyba że operator usługi Minos usunie je ręcznie — poproś go o to. Komunikat zniknie po 30 dniach.';
$l['minos_withdraw_ended_brak_klucza'] = 'brama od 30 dni nie zna klucza API, pod którym je przekazano';
$l['minos_withdraw_ended_inny_klucz'] = 'klucza API, pod którym je przekazano, nie ma w ustawieniach od 30 dni';
$l['minos_withdraw_ended_inny_adres'] = 'poprzedni adres bramy, pod który je przekazano, nie potwierdził wycofania przez 30 dni od jego zmiany';
$l['minos_notice_withdraw_unknown_key'] = 'Brama nie zna klucza API, pod którym przekazano teksty postów do sprawdzenia przez człowieka (brak_klucza), więc wtyczka nie może ich wycofać. Poproś operatora usługi Minos o wycofanie zgłoszeń tego klucza. Klucz w ustawieniach możesz już zmienić; wtyczka ponawia wycofanie jeszcze 30 dni od pierwszej takiej odpowiedzi bramy, a potem je kończy.';
$l['minos_notice_key_kept'] = 'Nie zmieniono klucza API: pod obecnym kluczem przekazano teksty postów do sprawdzenia przez człowieka, a tylko ten klucz może je wycofać. Ustaw „Przekazuj tekst postu do sprawdzenia przez człowieka” na „nie”, zapisz ustawienia, poczekaj, aż przy tym ustawieniu zniknie informacja o wycofaniu czekającym na potwierdzenie bramy (zwykle kilka minut), i dopiero wtedy zmień klucz. Klucz, którego brama nie zna (kod: brak_klucza), możesz zmienić, gdy tylko odpowie tak na dowolne zapytanie wtyczki.';
$l['minos_notice_consent_kept'] = 'Nie udało się zapisać wycofania zgody na przekazywanie tekstów postów, więc zgoda pozostaje włączona. Wyłącz ją ponownie.';
$l['minos_reports_waiting'] = 'Zgłoszenia błędnych werdyktów czekające na wysłanie: {1}.';
$l['minos_withdrawals_waiting'] = 'Wycofania zgody czekające na potwierdzenie bramy: {1}. Wtyczka ponawia je, także gdy jest wyłączona. Do czasu potwierdzenia nie unieważniaj klucza API i nie odinstalowuj wtyczki.';
$l['minos_text_lost'] = 'Brama policzyła zgłoszenie błędnego werdyktu, ale przekazany z nim tekst postu nie został przyjęty do sprawdzenia i przepadł (ostatnio: {1}). Nie będzie wysyłany ponownie.';
$l['minos_withdraw_button'] = 'Wycofaj tekst ze sprawdzania';
$l['minos_withdraw_queued'] = 'Wycofanie tekstu zapisane: zadanie wtyczki wyśle je do bramy i będzie ponawiać aż do potwierdzenia.';
$l['minos_withdraw_failed'] = 'Nie udało się zapisać wycofania tekstu. Spróbuj ponownie.';

$l['minos_acp_title'] = 'Minos — moderacja postów';
$l['minos_acp_menu'] = 'Minos — dziennik';
$l['minos_acp_permission'] = 'Czy może przeglądać dziennik Minosa?';
$l['minos_acp_config'] = 'Konfiguracja';
$l['minos_acp_state'] = 'Stan';
$l['minos_acp_state_active'] = 'Działa';
$l['minos_acp_state_disabled'] = 'Wyłączona';
$l['minos_acp_state_problems'] = 'Nie wysyła postów do oceny — nowe posty dostają tryb awaryjny: {1}';
$l['minos_acp_webhook'] = 'Adres webhooka';
$l['minos_acp_mode'] = 'Tryb awaryjny';
$l['minos_acp_figures'] = 'Werdykty z ostatnich 7 dni';
$l['minos_acp_figures_desc'] = 'Czas od przyjęcia postu przez bramę (odpowiedź 202) do doręczenia werdyktu i liczba werdyktów według rodzaju. Liczone z tabeli wtyczki: bez treści postów i bez zapytań do bramy.';
$l['minos_acp_figures_p50'] = 'Czas do werdyktu — mediana (P50)';
$l['minos_acp_figures_p95'] = 'Czas do werdyktu — 95. percentyl (P95)';
$l['minos_acp_figures_timed'] = 'Werdykty, z których liczono czas';
$l['minos_acp_figures_none'] = 'brak danych';
$l['minos_acp_seconds'] = '{1} s';
$l['minos_acp_minutes'] = '{1} min {2} s';
$l['minos_acp_attention'] = 'Posty, które wymagają uwagi';
$l['minos_acp_attention_desc'] = 'Posty zatrzymane w kolejce moderacji, posty czekające na werdykt, posty opublikowane bez oceny w trybie fail-open, posty opublikowane z maską bramy (ocenzurowane) i posty, o których przed werdyktem zdecydował człowiek (np. poprawione przez moderatora). Posty z sygnałem wsparcia mają własną listę niżej.';
$l['minos_acp_support'] = 'Posty z sygnałem wsparcia';
$l['minos_acp_support_desc'] = 'Posty, przy których brama zasygnalizowała, że autor może potrzebować wsparcia (wsparcie) — niezależnie od werdyktu. Każdy taki post trafia też do zgłoszeń w panelu moderatora (Zgłoszona zawartość). Wtyczka nigdy nie usuwa, nie odrzuca ani nie ukrywa takiego postu sama i nie pisze do jego autora: post zostaje w kolejce albo opublikowany, aż zdecyduje człowiek.';
$l['minos_acp_log'] = 'Dziennik';
$l['minos_acp_none'] = 'Brak wpisów.';
$l['minos_acp_col_post'] = 'Post';
$l['minos_acp_col_status'] = 'Stan';
$l['minos_acp_col_verdict'] = 'Werdykt';
$l['minos_acp_col_categories'] = 'Kategorie';
$l['minos_acp_col_support'] = 'Wsparcie';
$l['minos_acp_col_masked'] = 'Tekst zamaskowany przez bramę';
$l['minos_acp_col_time'] = 'Czas';
$l['minos_acp_col_event'] = 'Zdarzenie';
$l['minos_acp_col_code'] = 'Kod';
$l['minos_acp_support_yes'] = 'Tak — okaż autorowi wsparcie';
$l['minos_acp_reports'] = 'Zgłoszenia błędnych werdyktów';
$l['minos_acp_reports_desc'] = 'Decyzje moderatorów przeciwne werdyktowi bramy, zgłaszane jej jako błędne werdykty.';
$l['minos_acp_reports_consent_on'] = 'Zgoda na przekazywanie tekstu postu: włączona.';
$l['minos_acp_reports_consent_off'] = 'Zgoda na przekazywanie tekstu postu: wyłączona — zgłoszenia zawierają tylko etykiety.';
$l['minos_acp_col_given'] = 'Werdykt bramy';
$l['minos_acp_col_decided'] = 'Decyzja moderatora';
$l['minos_acp_col_text'] = 'Tekst u recenzentów';
$l['minos_report_no_text'] = 'nie';
$l['minos_report_status_queued'] = 'Czeka na wysłanie';
$l['minos_report_status_sending'] = 'W trakcie wysyłania';
$l['minos_report_status_sent'] = 'Policzone przez bramę';
$l['minos_report_status_refused'] = 'Odrzucone przez bramę';
$l['minos_report_lastreporter'] = '{1} — Minos (sygnał bramy)';
$l['minos_support_report'] = 'Minos — wsparcie: brama zasygnalizowała, że autor tego postu może potrzebować pomocy (werdykt: {1}). Wtyczka nie usunęła ani nie ukryła postu i nie napisała do autora — zdecyduj, jak mu pomóc.';
$l['minos_support_report_after_decision'] = 'Minos — wsparcie: brama zasygnalizowała, że autor tego postu może potrzebować pomocy (werdykt: {1}). Werdykt przyszedł po decyzji moderatora lub edycji postu: wtyczka nie zmieniła postu i nie napisała do autora — zdecyduj, jak mu pomóc.';

$l['minos_modqueue_title'] = 'Minos:';
$l['minos_modqueue_status'] = 'stan: {1}';
$l['minos_modqueue_verdict'] = 'werdykt: {1}';
$l['minos_modqueue_categories'] = 'kategorie: {1}';
$l['minos_modqueue_support'] = 'wsparcie — autor może potrzebować pomocy (zobacz zgłoszenie)';
$l['minos_modqueue_masked'] = 'Tekst zamaskowany przez bramę (post został w kolejce, bo maski nie dało się opublikować):';

$l['minos_status_pending'] = 'Czeka na werdykt';
$l['minos_status_retry'] = 'Czeka na ponowną wysyłkę';
$l['minos_status_applying'] = 'W trakcie';
$l['minos_status_published'] = 'Opublikowany';
$l['minos_status_auto_published'] = 'Opublikowany bez oceny (tryb awaryjny fail-open)';
$l['minos_status_censored'] = 'Opublikowany ocenzurowany';
$l['minos_status_held'] = 'W kolejce moderacji';
$l['minos_status_deleted'] = 'Usunięty';
$l['minos_status_superseded'] = 'Rozstrzygnięty przez człowieka';
$l['minos_status_gone'] = 'Post nie istnieje';

$l['minos_reason_timeout'] = 'brak werdyktu w czasie';
$l['minos_reason_gateway_limit'] = 'brama nie przyjmie postu przed końcem czasu oczekiwania (limit albo przeciążenie)';
$l['minos_reason_config_error'] = 'błąd konfiguracji';
$l['minos_reason_not_configured'] = 'niekompletne ustawienia wtyczki — post nie został wysłany';
$l['minos_reason_no_text'] = 'post bez tekstu w treści (np. sam obrazek, film albo link bez opisu) — nic nie wysłano (sam tytuł nie jest oceniany)';
$l['minos_reason_text_error'] = 'nie udało się odczytać tekstu postu';
$l['minos_reason_edited'] = 'edytowany przez moderatora przed werdyktem';
$l['minos_reason_text_changed'] = 'tekst postu inny niż wysłany do oceny — decyduje człowiek';
$l['minos_reason_truncated'] = 'wpis dłuższy niż 3000 znaków — oceniono początek';
$l['minos_reason_apply_error'] = 'błąd przy stosowaniu werdyktu (3 próby) — decyduje człowiek';

$l['minos_event_config_error'] = 'Błąd konfiguracji';
$l['minos_event_retry'] = 'Ponowienie wysyłki';
$l['minos_event_recovered'] = 'Wysyłka znów działa';
$l['minos_event_timeout'] = 'Brak werdyktu w czasie';
$l['minos_event_text_error'] = 'Nie udało się odczytać tekstu postu';
$l['minos_event_error'] = 'Błąd przy obsłudze postu (krok w kolumnie „Kod”)';
$l['minos_event_resumed'] = 'Wtyczka znów włączona — posty czekające na werdykt wysłane ponownie';
$l['minos_event_report_retry'] = 'Zgłoszenie błędnego werdyktu: ponowienie wysyłki';
$l['minos_event_report_refused'] = 'Zgłoszenie błędnego werdyktu odrzucone przez bramę';
$l['minos_event_text_lost'] = 'Tekst ze zgłoszenia nieprzyjęty do sprawdzenia — przepadł';
$l['minos_event_withdraw_retry'] = 'Wycofanie zgody: ponowienie wysyłki';
$l['minos_event_withdraw_refused'] = 'Wycofanie zgody odrzucone przez bramę';
$l['minos_event_withdraw_waits'] = 'Wycofanie zgody czeka na klucz, pod którym przekazano teksty';
$l['minos_event_withdraw_left'] = 'Wycofanie zgody niepotwierdzone przy dezaktywacji albo odinstalowaniu';
$l['minos_event_withdraw_dropped'] = 'Wycofanie zgody zakończone bez potwierdzenia po 30 dniach';
$l['minos_event_withdraw_void'] = 'Wycofanie zgody zbędne: pod poprzednim kluczem albo adresem bramy nie przekazano żadnego tekstu';
$l['minos_event_withdrawn'] = 'Wycofanie zgody potwierdzone przez bramę';
