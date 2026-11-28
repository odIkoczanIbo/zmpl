<?php
/**
 * zmogilna — komunikator (wiadomości prywatne).
 *
 * Osobna strona TYLKO z komunikatorem, bez zakładek
 * Powiadomienia / Wiadomości / Ustawienia — te zostały na `powiadomienia.php`.
 *
 * Logika wiadomości, API (`social-api.php`) i wygląd są celowo te same co
 * na `powiadomienia.php` — nie powstaje drugi niezależny system wiadomości.
 * Różnica to układ: cała strona jest przyciemnionym tłem, a komunikator
 * pływa nad nim jako karta-modal (jak panel komentarzy w lightboksie).
 * Okno ma stałą wysokość, przewija się tylko lista rozmów i treść rozmowy,
 * a pole pisania stoi na dole karty.
 *
 * Strona jest renderowana po stronie klienta na danych z API, a stan
 * początkowy (liczniki, pierwsze porcje) dokłada serwer — dzięki temu lista
 * jest widoczna natychmiast, bez pustego ekranu w trakcie ładowania.
 *
 * Wymaga zalogowania — bez konta serwer odsyła na stronę główną.
 */

declare(strict_types=1);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require_once __DIR__ . '/social-lib.php';

$viewer = zm_current_user();
if ($viewer === null) {
    header('Location: index.php?login=1');
    exit;
}
if (zm_user_is_banned($pdo, (int) $viewer['id'])) {
    http_response_code(403);
    echo 'Twoje konto zostało zablokowane.';
    exit;
}

$myId = (int) $viewer['id'];

// stan początkowy — bez niego strona byłaby pusta do pierwszego odpytania API
$initialMessages = zm_message_unread($pdo, $myId);
$initialThreads = zm_message_threads($pdo, $myId, 40);

/*
 * Otwieranie rozmowy z profilu: wiadomosci.php?to=<id>
 *
 * Bez tego parametru strona pokazywała pustą listę rozmów i nie było gdzie
 * wpisać pierwszej wiadomości — formularz istnieje tylko przy otwartym wątku,
 * a wątek otwierał się wyłącznie kliknięciem w istniejącą rozmowę. Nowy
 * kontakt nie miał więc jak zacząć.
 *
 * Robimy to po stronie serwera, nie w JS, żeby pole do pisania było widoczne
 * od razu w pierwszym HTML-u — bez mignięcia pustego ekranu.
 */
$composePartner = null;
$composeItems = [];
$composeError = '';

$toId = (int) ($_GET['to'] ?? 0);
if ($toId > 0) {
    if ($toId === $myId) {
        $composeError = 'Nie możesz napisać wiadomości do siebie.';
    } else {
        $st = $pdo->prepare(
            'SELECT id, username, display_name, is_banned, profile_public,
                    avatar_path, avatar_updated_at, last_seen, show_online
               FROM users WHERE id = :id LIMIT 1'
        );
        $st->execute(['id' => $toId]);
        $partner = $st->fetch();

        if (!$partner) {
            $composeError = 'Takie konto już nie istnieje.';
        } elseif ((int) ($partner['is_banned'] ?? 0) === 1) {
            $composeError = 'To konto zostało zablokowane przez administratora.';
        } elseif (zm_social_blocked_either($pdo, $myId, $toId)) {
            $composeError = 'Nie można napisać — jedno z kont was zablokowało drugie.';
        } else {
            $composePartner = $partner;
            $composeItems = zm_message_thread($pdo, $myId, $toId);
            // otwarcie wątku od razu oznacza go jako przeczytany
            zm_message_mark_read($pdo, $myId, $toId);
            $initialMessages = zm_message_unread($pdo, $myId);
        }
    }
}

/*
 * PIERWSZE WEJŚCIE — powitanie od administracji.
 *
 * Gdy konto nie ma jeszcze ANI JEDNEJ rozmowy, otwieramy wątek z
 * administracją i pokazujemy wiadomości powitalne dokładnie tak, jakby ktoś
 * już do nas napisał: ta sama bańka, ta sama kolumna, to samo okno, co
 * zwykła rozmowa — nie żaden baner na środku strony.
 *
 * To nie jest prawdziwe konto (`id = 0`), więc skrypt nie odpytuje wątku
 * i nie pozwala wysłać wiadomości „do nikogo” — próba pisania otwiera wybór
 * rozmówcy. Powitanie znika samo: pierwsza rozmowa ląduje na liście i przy
 * następnym wejściu strona startuje już od niej.
 */
$welcomeMode = false;
if ($composePartner === null && $composeError === '' && !$initialThreads) {
    $welcomeMode = true;
    $now = (int) (microtime(true) * 1000);
    $composeItems = [
        ['id' => -1, 'mine' => false, 'read' => true, 'ts' => $now,
         'body' => 'Witamy w komunikatorze lokalnym zMogilna :e04:'],
        ['id' => -2, 'mine' => false, 'read' => true, 'ts' => $now + 1200,
         'body' => 'Piszemy tu tylko z ludźmi z okolicy — bez reklam, bez pośredników i bez algorytmów.'],
        ['id' => -3, 'mine' => false, 'read' => true, 'ts' => $now + 2400,
         'body' => 'Naciśnij „nowa rozmowa” przy ikonie dymka w górnym pasku — zobaczysz wszystkie zarejestrowane osoby i wybierzesz, do kogo napisać.'],
    ];
}

/*
 * Karta rozmówcy otwieranego przy wejściu: dla `?to=` liczona z bazy,
 * dla powitania zdefiniowana wprost. `$composeCard !== null` znaczy
 * „wątek otwarty od pierwszego HTML-u” — od tego warunku zależy też
 * ukrycie panelu i klasa `has-thread` na siatce.
 */
$composeCard = null;
if ($composePartner !== null) {
    $composeCard = zm_social_user_card($pdo, $composePartner);
} elseif ($welcomeMode) {
    $composeCard = [
        'id'         => 0,
        'name'       => 'Administracja',
        'username'   => 'administracja',
        'avatar'     => '',
        'url'        => '',
        'isPrivate'  => false,
        'show_online'=> false,
        'online'     => false,
    ];
}

$cssVer = (string) (filemtime(__DIR__ . '/konto.css') ?: 1);
$theme = (isset($_COOKIE['zmogilna-theme']) && $_COOKIE['zmogilna-theme'] === 'light') ? 'light' : 'dark';

function zpn_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Ścieżka względna aplikacji (działa też w podkatalogu). */
function zpn_path(string $file): string
{
    $base = zm_base_path();
    return ($base === '' ? '' : $base) . '/' . $file;
}

/**
 * Zamienia adresy http(s) w bezpiecznie wyprowadzamy tekst (JUŻ zescape'owany
 * przez zpn_h) na klikalne linki. Działa na kodzie HTML, nie na surowym
 * tekście — `&amp;` w adresie wraca do `&` tylko wewnątrz href, a w etykiecie
 * zostaje, dzięki czemu nic się nie odkotwicza.
 */
function zpn_linkify(string $escaped): string
{
    return preg_replace_callback(
        '~(https?://[^\s<>"\']+)~iu',
        static function (array $m): string {
            $url = $m[1];
            $tail = '';
            if (preg_match('~([.,;:!?)\]}]+)$~u', $url, $t)) {
                $tail = $t[1];
                $url  = mb_substr($url, 0, -mb_strlen($tail));
            }
            // href bierze „prawdziwe” znaki; etykieta zostaje w formie escape
            $href = str_replace(
                ['&amp;', '&lt;', '&gt;', '&quot;', '&#39;'],
                ['&', '<', '>', '"', "'"],
                $url
            );
            return '<a href="' . zpn_h($href) . '" target="_blank" rel="noopener noreferrer nofollow">'
                 . $url . '</a>' . $tail;
        },
        $escaped
    );
}

function zpn_emoji_ids(): array
{
    $ids = [];
    for ($i = 1; $i <= 20; $i++) {
        $ids[] = 'e' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
    }
    return $ids;
}

function zpn_emojify(string $escaped): string
{
    $known = zpn_emoji_ids();
    return preg_replace_callback(
        '/:e(\d{2}):/',
        static function (array $m) use ($known): string {
            $id = 'e' . $m[1];
            if (!in_array($id, $known, true)) {
                return $m[0];
            }
            $label = 'Emotka ' . (int) $m[1];
            return '<img class="chat-emoji" src="' . zpn_h(zpn_path('emotki/' . $id . '.png'))
                 . '" alt="' . zpn_h($label) . '" title="' . zpn_h($label) . '">';
        },
        $escaped
    );
}

?>
<!DOCTYPE html>
<html lang="pl" data-theme="<?= $theme ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Wiadomości — zMogilna.pl</title>
<link rel="stylesheet" href="<?= zpn_h(zpn_path('zmogilna-ui.css')) ?>?v=<?= (int) $cssVer ?>">
<link rel="stylesheet" href="<?= zpn_h(zpn_path('konto.css')) ?>?v=<?= (int) $cssVer ?>">
<style>
/* Style są tu, a nie w konto.css, bo dotyczą wyłącznie tej strony —
   konto.css obsługuje profil i panel konta, których ten układ nie psuje. */
header.top{ --hdr-tools-w:136px }
.msg-modal .site-brand{ left:calc(164px + env(safe-area-inset-left, 0px)) }
@media (max-width:640px){
  header.top{ --hdr-tools-w:122px }
  .msg-modal .site-brand{ left:calc(142px + env(safe-area-inset-left, 0px)) }
}

/*
 * JEDNA reguła zamiast poprawek po elemencie.
 *
 * Domyślne `[hidden]{display:none}` siedzi w stylach przeglądarki (UA), a każda
 * nasza reguła z `display` je bije — przy remisie specyficzności wygrywa autor.
 * Dlatego `.typing-row{display:flex}` kasował atrybut `hidden` i trzy kropki
 * imitujące pisanie wisiały non-stop, choć nikt nic nie pisał. To samo z
 * `.thread{display:flex}` i panelem rozmowy — ten był widoczny od razu po
 * wejściu na stronę i nie znikał po przycisku „wstecz".
 *
 * `!important` przywraca oczywisty sens atrybutu: ukryty znaczy ukryty.
 * Sprawdza to tools/test-hidden-browser.js w prawdziwym Chrome — jsdom tego
 * nie widzi, bo nie implementuje reguły UA dla `hidden`.
 */
[hidden]{ display:none !important }

.icon-btn{
  background:none; border:none; color:var(--ink-dim); cursor:pointer;
  font-size:15px; line-height:1; padding:4px 6px; border-radius:6px;
}
.icon-btn:hover{ color:var(--gold) }
.icon-btn.del:hover{ color:var(--clay) }

.empty-state{
  border:1px dashed var(--line-strong); border-radius:12px;
  padding:38px 20px; text-align:center; color:var(--ink-dim); font-size:13.5px;
}
.empty-state b{
  display:block; font-family:'Fraunces',serif; font-weight:500;
  font-size:16px; color:var(--ink); margin-bottom:5px;
}
.notice{
  border:1px solid var(--line-strong); border-radius:11px;
  padding:12px 15px; font-size:13px; color:var(--ink-dim); line-height:1.6; margin-bottom:14px;
}

/* ---- wiadomości: lista rozmów + wątek ---- */
/*
 * `minmax(0,1fr)`, nie `1fr`.
 *
 * `1fr` to skrót na `minmax(auto,1fr)`, a `auto` na minimum ścieżki to
 * min-content jej elementu. Długie `white-space:nowrap` w podglądzie rozmowy
 * wystawiało ten min-content w górę: ścieżka skakała do 528 px przy
 * viewportcie 390 px, więc telefon dostawał poziomy suwak. Na desktopie było
 * widać tylko przy bardzo długiej nazwie albo podglądzie.
 *
 * Sprawdzone w Chrome w realnym zalogowanym widoku: samo `1fr` daje 156 px
 * nadmiaru, samo `minmax(0,1fr)` daje 0. Drugi niezależny naprawiacz to
 * `min-width:0` na dziecku ścieżki — zeruje automatyczne minimum elementu
 * grida, które właśnie karmiło ścieżkę. Wybraliśmy `minmax(0,1fr)`, bo
 * naprawia samą przyczynę (zbyt duże minimum ścieżki), a nie objaw.
 */
.msg-grid{ display:grid; grid-template-columns:minmax(0,1fr); gap:18px }
@media (min-width:840px){
  .msg-grid.has-thread{ grid-template-columns:300px minmax(0,1fr) }
}
/*
 * Telefon (poniżej 840 px): komunikator jak w WhatsApp. Lista rozmów i otwarty
 * wątek nigdy nie leżą obok siebie — otwarcie wątku chowa listę i rozciąga
 * rozmowę na cały panel, a powrót (przycisk „wstecz" w nagłówku albo strzałka
 * przeglądarki) zdejmuje `.has-thread` i pokazuje listę z powrotem.
 *
 * Wysokość: panel wiadomości wypełnia resztę ekranu po nagłówku i zakładkach
 * (flex:1 w łańcuchu `.wrap` → `main` → `#panelMsgs`), a `.thread-body`
 * przewija bańki WEWNĄTRZ — sama strona nie przesuwa się ani o piksel.
 * Podłoga `min-height` trzyma sensowną wysokość, gdy ekran jest wyjątkowo niski
 * albo klawiatura zajmuje większość przekątnej.
 */
@media (max-width:839px){
  .msg-grid.has-thread > div:first-child{ display:none }
  .msg-list{ max-height:none }
  .thread{ min-height:min(62dvh, 520px) }
  .thread-body{ max-height:none }
  /* strzałka „wstecz" ląduje z lewej strony nagłówka, jak w messaging apps */
  #threadBack{ order:-1; margin-left:0 }
}
.msg-list{ display:flex; flex-direction:column; gap:7px; max-height:560px; overflow:auto }
.msg-row{
  display:flex; gap:11px; align-items:center; text-align:left; width:100%;
  background:var(--card); border:1px solid var(--line); border-radius:10px;
  padding:10px 12px; cursor:pointer; color:var(--ink); font-family:inherit;
}
.msg-row:hover{ border-color:var(--gold) }
.msg-row.is-on{ border-color:var(--gold); background:rgba(201,162,39,0.07) }
.msg-row.unread{
  border-color:rgba(201,162,39,0.42);
  background:rgba(201,162,39,0.05);
  position:relative;
}
.msg-row.unread::before{
  content:""; position:absolute; left:0; top:10px; bottom:10px; width:3px;
  background:var(--gold); border-radius:0 3px 3px 0;
}
.msg-av{
  width:36px; height:36px; border-radius:50%; flex-shrink:0; overflow:hidden;
  border:1px solid var(--line-strong); background:var(--bg-alt);
  display:flex; align-items:center; justify-content:center;
  font-family:'Fraunces',serif; font-size:14px; color:var(--gold);
}
.msg-av img{ width:100%; height:100%; object-fit:cover }
.msg-av-wrap{ position:relative; flex-shrink:0 }
.msg-av-wrap .unread-dot{
  position:absolute; right:-1px; bottom:-1px; width:10px; height:10px;
  background:var(--gold); border-radius:50%; border:2px solid var(--card);
}
/* zielona kropka obecności — lewy dolny róg awatara, kontrastuje z licznikiem */
.msg-av-wrap .av-dot{
  position:absolute; left:-1px; bottom:-1px; width:10px; height:10px;
  background:#2ecc71; border-radius:50%; border:2px solid var(--card);
}
/*
 * UWAGA: `overflow` + `text-overflow:ellipsis` działają TYLKO na elemencie
 * blokowym. `.msg-name` i `.msg-last` to w HTML-u `<span>`, czyli inline —
 * dopóki nie ustawimy jawnie `display`, przeglądarka po cichu ignoruje
 * wielokropek, długi podgląd wypychał układ za krawędź kolumny, a `.msg-list`
 * pokazywał poziomy suwak do przewijania podglądu w bok.
 *
 * `min-width:0` przy elemeście flexowym jest tu obowiązkowe: bez niego flex
 * nie pozwala się kurczyć poniżej szerokości treści, więc samo wcięcie
 * wielokropka nie zadziała.
 */
.msg-info{ flex:1; min-width:0; overflow:hidden }
.msg-name{
  font-size:13.5px; font-weight:600; display:flex;
  justify-content:space-between; gap:8px; min-width:0;
}
.msg-name b{ min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap }
.msg-name time{ font-family:'JetBrains Mono',monospace; font-size:10px; color:var(--ink-dim); font-weight:400; flex-shrink:0 }
.msg-last{
  display:block;
  font-size:12px; color:var(--ink-dim); line-height:1.4; margin-top:2px;
  overflow:hidden; text-overflow:ellipsis; white-space:nowrap;
}

.thread{
  border:1px solid var(--line); border-radius:12px; background:var(--card);
  display:flex; flex-direction:column; min-height:440px;
}
.thread-head{
  display:flex; align-items:center; gap:11px; padding:13px 15px;
  border-bottom:1px solid var(--line); flex-wrap:wrap;
}
/*
 * Nazwa w nagłówku wątku bywa jednym długim tokenem bez spacji
 * ("BartlomiejDlugaNazwaUzytkownika..."). Bez `overflow:hidden` taki token
 * rozpychał `#threadName` do ~475 px w kartce mającej 322 px, a `.thread-head`
 * ma `overflow:visible` — wyciek szedł więc aż do `documentElement` i na
 * telefonie pojawiał się poziomy suwak na całą stronę (149 px nadmiaru).
 * `min-width:0` na rodzicu tego nie lapi: zeruje automatyczne minimum elementu
 * flex, ale nie ogranicza widocznego overflow z jego wnętrza.
 */
.thread-head b{
  font-size:14.5px; display:block;
  min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;
}
.thread-who{ min-width:0 }
.thread-head a{ color:var(--teal); text-decoration:none; font-size:12px }
.thread-head a:hover{ color:var(--gold) }
/* akcje w nagłówku: wyczyść rozmowę i blokada (na hover czerwone) */
.thread-block:hover, .thread-clear:hover{ color:#e04747; border-color:#e04747 }
.icon-btn.thread-block svg, .icon-btn.thread-clear svg{ width:15px; height:15px }
/* powrót do listy (na telefonie ku lewej, na desce przy prawej krawędzi) */
.thread-back{ margin-left:auto; font-size:18px }
.thread-body{ flex:1; min-height:0; padding:16px; display:flex; flex-direction:column; gap:9px; overflow-y:auto; overflow-x:hidden }
.msg-row-item{ display:flex; align-items:flex-end; gap:8px; min-width:0; max-width:100% }
.msg-row-item.is-mine{ flex-direction:row-reverse }

/*
 * Zaślepka (gdy jeszcze nie ma żadnej wiadomości) musi się rozciągać na całą
 * szerokość — inaczej flex kolumnowy nada jej szerokość treści.
 */
.msg-row-item.is-empty{ align-items:stretch }
.msg-row-item.is-empty .bubble{ max-width:100%; align-self:stretch }

/*
 * BUBBLE
 *
 * `min-width: 0` jest tu kluczowe: dziecko flexa ma domyślnie
 * `min-width: auto`, więc długa wiadomość rozpycha wiersz i pojawia się
 * POZIOMY suwak przewijania. Dopiero `min-width: 0` pozwala bąbelką się
 * zwijać do szerokości kolumny i łamać tekst w środku.
 *
 * Długie wiadomości przycinamy do kilku linii (`.clamped`) z przyciskiem
 * „pokaż więcej" — czytelne i bez rozpychania layoutu.
 */
.bubble{
  position:relative;
  min-width:0; max-width:min(78%, 520px);
  padding:8px 12px 6px; border-radius:14px;
  font-size:13.5px; line-height:1.5;
  overflow-wrap:anywhere; word-break:break-word; white-space:pre-wrap;
}
.msg-row-item.is-them .bubble{ background:var(--bg-alt); border:1px solid var(--line); border-bottom-left-radius:4px }
.msg-row-item.is-mine .bubble{ background:rgba(201,162,39,0.16); border:1px solid rgba(201,162,39,0.34); border-bottom-right-radius:4px }

/* Awatar przy wiadomości — po lewej dla cudzych, po prawej dla własnych. */
.msg-row-item .msg-av{ width:28px; height:28px; font-size:11.5px; margin-bottom:2px }

.bubble .text{
  display:block; overflow:hidden;
}
/* Stan przycięty: maks. 6 linii, reszta po rozwinięciu. */
.bubble.is-clamped .text{
  display:-webkit-box; -webkit-box-orient:vertical; -webkit-line-clamp:6;
  overflow:hidden;
}
/* Rozwinięte — wracamy do zwykłego bloku, treść ma być w całości widoczna. */
.bubble.is-open .text{ display:block; overflow:visible }
.bubble-toggle{
  display:block; margin-top:5px; padding:0; background:none; border:none;
  color:var(--teal); cursor:pointer; font-family:inherit; font-size:11.5px;
  text-align:left;
}
.bubble-toggle:hover{ color:var(--gold); text-decoration:underline }

.bubble time{
  display:block; font-family:'JetBrains Mono',monospace; font-size:9.5px;
  color:var(--ink-dim); margin-top:3px;
}
/* Znacznik „wysłana / przeczytana" tylko przy własnych — cudzych nie ma sensu. */
.msg-last.is-typing{ color:var(--teal); font-style:italic; font-weight:600 }
.bubble .state{ color:var(--gold) }

/* Etykieta „pisze…" w nagłówku wątku — duplikat kropkownika dla szerszych ekranów.
   Bez `margin-left:auto`: przycisk zamknięcia już odpycha się do prawej. */
.msg-typing-label{
  font-size:11.5px; font-style:italic; flex-shrink:0;
  color:var(--teal); animation:zmTypingFade 1.2s infinite ease-in-out;
}
@keyframes zmTypingFade{ 0%,100%{ opacity:.4 } 50%{ opacity:1 } }
@media (max-width:640px){ .msg-typing-label{ display:none } }

/* Separator dnia / godziny */
.msg-sep{
  align-self:center; font-family:'JetBrains Mono',monospace;
  font-size:9.5px; letter-spacing:.06em; text-transform:uppercase;
  color:var(--ink-dim); opacity:.75; margin:4px 0;
}

/*
 * KROPKI „pisze”
 *
 * Trzy kropki w bańce rozmówcy, dokładnie jak w komunikatorach: pojawiają
 * się u partnera, gdy ten pisze. Animacja to przesunięcie + przyciemnienie.
 *
 * Kropki stoją NAD polem pisania, a nie w jego przewijanej treści — dzięki
 * temu nie uciekają przy nowych wiadomościach. Z tego samego powodu trzeba było
 * dać im dolny odstęp: bez niego siadały na górnej krawędzi ramki formularza
 * i czytały się jak część pola do pisania. Padding boczny = padding
 * `.thread-body`, żeby kropki stały w tej samej kolumnie co bąbelki.
 */
.typing-row{
  display:flex; align-items:flex-end; gap:8px;
  padding:0 16px 12px;
}
.typing-bubble{
  display:inline-flex; align-items:center; gap:4px;
  min-width:44px; padding:10px 13px; border-radius:14px;
  background:var(--bg-alt); border:1px solid var(--line);
  border-bottom-left-radius:4px;
}
.typing-bubble i{
  width:6px; height:6px; border-radius:50%; background:var(--ink-dim);
  display:block; animation:zmTypingDot 1.2s infinite ease-in-out;
}
.typing-bubble i:nth-child(2){ animation-delay:.18s }
.typing-bubble i:nth-child(3){ animation-delay:.36s }
@keyframes zmTypingDot{
  0%, 60%, 100%{ transform:translateY(0); opacity:.45 }
  30%{ transform:translateY(-4px); opacity:1 }
}
@media (prefers-reduced-motion: reduce){
  .typing-bubble i{ animation:none; opacity:.7 }
}

/* Pasek przewijania wątku — cienki, w kolorze motywu, zamiast szarego prostokąta. */
.thread-body::-webkit-scrollbar{ width:8px }
.thread-body::-webkit-scrollbar-track{ background:transparent }
.thread-body::-webkit-scrollbar-thumb{
  background:var(--line-strong); border-radius:8px; border:2px solid transparent;
  background-clip:padding-box;
}
.thread-body::-webkit-scrollbar-thumb:hover{ background:var(--ink-dim); background-clip:padding-box }
.msg-list::-webkit-scrollbar{ width:8px }
.msg-list::-webkit-scrollbar-track{ background:transparent }
.msg-list::-webkit-scrollbar-thumb{ background:var(--line-strong); border-radius:8px }
.thread-body{ scrollbar-width:thin; scrollbar-color:var(--line-strong) transparent }
.msg-list{ scrollbar-width:thin; scrollbar-color:var(--line-strong) transparent }
.thread-form{ display:flex; gap:9px; padding:13px 15px; border-top:1px solid var(--line) }
.thread-form .thread-input{
  flex:1; min-height:44px; max-height:140px; overflow-y:auto;
  background:var(--bg); color:var(--ink); border:1px solid var(--line-strong);
  border-radius:9px; padding:10px 12px; font-family:'Inter',sans-serif; font-size:16px;
  line-height:1.5; white-space:pre-wrap; overflow-wrap:anywhere;
}
.thread-form .thread-input:focus{ outline:none; border-color:var(--gold) }
.thread-form .thread-input:empty:before{ content:attr(data-placeholder); color:var(--ink-dim); pointer-events:none }
.compose-emoji{
  display:inline-block; width:1.75em; height:1.75em; vertical-align:-.5em;
  object-fit:contain; margin:0 1px; user-select:none;
  animation:emojiPop .34s cubic-bezier(.2,.9,.3,1.35) both;
}

/* ---- ustawienia ---- */
.setting{
  display:flex; align-items:flex-start; justify-content:space-between; gap:16px;
  border:1px solid var(--line); border-radius:11px; padding:13px 15px;
  background:var(--card); margin-bottom:8px;
}
.setting-main{ flex:1; min-width:0 }
.setting-main b{ font-size:14px; display:block; margin-bottom:3px }
.setting-main span{ font-size:12.5px; color:var(--ink-dim); line-height:1.55; display:block }
.setting.is-locked{ border-style:dashed; opacity:.85 }
.setting-tag{
  font-family:'JetBrains Mono',monospace; font-size:9.5px; letter-spacing:.05em;
  text-transform:uppercase; color:var(--ink-dim); border:1px solid var(--line-strong);
  border-radius:5px; padding:1px 6px; margin-left:8px; white-space:nowrap;
}
.switch{ position:relative; width:44px; height:25px; flex-shrink:0; margin-top:2px }
.switch input{ position:absolute; opacity:0; width:100%; height:100%; margin:0; cursor:pointer }
.switch .track{
  position:absolute; inset:0; border-radius:13px; background:var(--bg-alt);
  border:1px solid var(--line-strong); transition:background .2s,border-color .2s; pointer-events:none;
}
.switch .knob{
  position:absolute; top:3px; left:3px; width:17px; height:17px; border-radius:50%;
  background:var(--ink-dim); transition:transform .2s,background .2s; pointer-events:none;
}
.switch input:checked ~ .track{ background:rgba(201,162,39,0.3); border-color:var(--gold) }
.switch input:checked ~ .knob{ transform:translateX(19px); background:var(--gold) }
.switch input:disabled{ cursor:not-allowed }
.switch input:disabled ~ .track{ opacity:.5 }

.toast{
  position:fixed; left:50%; bottom:26px; transform:translateX(-50%) translateY(20px);
  background:var(--card); border:1px solid var(--gold); color:var(--ink);
  border-radius:10px; padding:11px 20px; font-size:13.5px;
  opacity:0; pointer-events:none; transition:opacity .2s,transform .2s; z-index:60;
  max-width:min(520px,92vw); text-align:center;
}
.toast.show{ opacity:1; transform:translateX(-50%) translateY(0) }

/* ---- KOMUNIKATOR JAKO MODAL NA CAŁEJ STRONIE ----
 * Cała strona to przyciemnione tło (`.wrap` ma stałą wysokość okna), a nad nim
 * pływa karta `.msg-modal` z nagłówkiem i panelem wiadomości — tak samo jak
 * panel komentarzy w lightboksie na stronie głównej.
 *
 * Wymiary pilnuje tools/test-wiadomosci-layout.php:
 *   - `.wrap` ma dokładnie 100dvh, więc strona nigdy nie rośnie w dół,
 *   - margines tła (18px) + dolne wcięcie karty (16px) trzymają pole pisania
 *     w oknie: dolna krawędź formularza to `innerH - 34px`,
 *   - przewijają się TYLKO lista rozmów i treść wątku — karta ma overflow:hidden.
 */
.wrap{
  display:flex; align-items:center; justify-content:center;
  max-width:none; margin:0; padding:18px;
  height:100dvh; max-height:100dvh; overflow:hidden;
  background:rgba(0,0,0,0.55);
}
html[data-theme="light"] .wrap{ background:rgba(0,0,0,0.30) }
.msg-modal{
  position:relative;              /* kotwica dla nakładki „nowa rozmowa" */
  display:flex; flex-direction:column;
  width:min(1080px, 100%); height:100%; min-height:0;
  background:var(--card); border:1px solid var(--line-strong);
  border-radius:14px; overflow:hidden;
  box-shadow:0 30px 80px rgba(0,0,0,0.5);
}
/* ---- wybór rozmówcy („nowa rozmowa”) ----
 * Nakładka nad kartą komunikatora: przyciemnione tło i wyśrodkowana karta
 * z wyszukiwarką oraz listą zarejestrowanych osób. Kliknięcie tła zamyka
 * wybór, kliknięcie wiersza otwiera rozmowę i chowa nakładkę. */
.conv-picker{
  position:absolute; inset:0; z-index:40; padding:18px;
  background:rgba(0,0,0,0.5);
  display:flex; align-items:center; justify-content:center;
}
.conv-picker .conv-card{
  display:flex; flex-direction:column; min-height:0;
  width:min(440px,100%); max-height:100%;
  background:var(--card); border:1px solid var(--line-strong);
  border-radius:14px; overflow:hidden;
  box-shadow:0 24px 60px rgba(0,0,0,0.5);
}
.conv-picker .conv-head{
  display:flex; align-items:center; gap:10px; flex-shrink:0;
  padding:13px 15px; border-bottom:1px solid var(--line);
}
.conv-picker .conv-head b{ font-size:14.5px }
.conv-picker .conv-close{ margin-left:auto }
.conv-picker .conv-search{ flex-shrink:0; padding:11px 15px; border-bottom:1px solid var(--line) }
.conv-picker .conv-search input{
  width:100%; background:var(--bg); color:var(--ink);
  border:1px solid var(--line-strong); border-radius:9px;
  padding:10px 12px; font-family:'Inter',sans-serif; font-size:16px;
}
.conv-picker .conv-search input:focus{ outline:none; border-color:var(--gold) }
.conv-picker .conv-list{
  flex:1; min-height:0; overflow-y:auto;
  padding:9px; display:flex; flex-direction:column; gap:6px;
}
.conv-note{ padding:22px 14px; text-align:center; color:var(--ink-dim); font-size:13px }
@media (max-width:640px){
  .conv-picker{ padding:0 }
  .conv-picker .conv-card{ width:100%; height:100%; max-height:100%; border-radius:0; border:none }
}
.msg-modal header.top{ flex-shrink:0; padding:13px 18px }
.msg-tools{
  position:absolute; top:13px; right:18px; z-index:39;
  display:flex; align-items:center; gap:8px;
}
.msg-modal main{ flex:1; min-height:0; display:flex; flex-direction:column; padding:16px 18px }
#panelMsgs{ display:flex; flex-direction:column; flex:1; min-height:0 }
#panelMsgs .msg-grid{ flex:1 1 auto; min-height:0; align-content:stretch }
#panelMsgs .msg-list{ max-height:none; min-height:0 }
#panelMsgs .thread{ align-self:stretch }

/* ---- klikalne linki w bąbelkach ---- */
.bubble .text a{ color:var(--teal); text-decoration:underline; overflow-wrap:anywhere; word-break:break-word }
.bubble .text a:hover{ color:var(--gold) }

/* ---- przyciski przy kompozytorze ---- */
.thread-form{ position:relative }
.emoji-btn{
  flex-shrink:0; width:44px; height:44px; border-radius:9px; border:1px solid var(--line-strong);
  background:var(--bg); color:var(--ink-dim); cursor:pointer;
  display:flex; align-items:center; justify-content:center; padding:0;
}
.emoji-btn svg{ width:19px; height:19px }
.emoji-btn:hover{ color:var(--gold); border-color:var(--gold) }
.emoji-btn.is-on{ color:var(--gold); border-color:var(--gold) }
/* oba panele wystają NAD formularzem, dokładnie jak podpowiedzi w komunikatorach */
.chat-extras{
  position:absolute; left:0; right:0; bottom:calc(100% + 8px);
  z-index:30; pointer-events:none;
}
.chat-extras > *{ pointer-events:auto }
/* `hidden` w author-CSS z display:grid/flex nie działa — trzeba wymusić associety */
.emoji-panel[hidden], .link-preview[hidden]{ display:none !important }
.emoji-panel{
  background:var(--card); border:1px solid var(--line-strong); border-radius:12px;
  box-shadow:0 14px 40px rgba(0,0,0,.35); padding:12px;
  display:grid; grid-template-columns:repeat(5, 50px); gap:6px; justify-content:center;
  max-height:min(62vh, 360px); overflow:auto;
}
.emoji-panel .em{
  width:50px; height:50px; border:none; background:transparent; cursor:pointer;
  border-radius:9px; padding:3px; display:flex; align-items:center; justify-content:center;
  transition:transform .18s ease, background-color .18s ease;
}
.emoji-panel .em img{
  width:100%; height:100%; object-fit:contain; pointer-events:none;
  animation:emojiFloat 3.2s ease-in-out infinite;
}
.emoji-panel .em:nth-child(3n) img{ animation-delay:.45s }
.emoji-panel .em:nth-child(4n) img{ animation-delay:.9s }
.emoji-panel .em:hover{ background:var(--bg-alt); transform:translateY(-2px) scale(1.05) }
.emoji-panel .em:active{ transform:scale(.94) }
.emoji-panel .em.just-added img{ animation:emojiPop .42s ease-out }
@keyframes emojiFloat{
  0%,100%{ transform:translateY(0) rotate(-1deg) }
  50%{ transform:translateY(-2px) rotate(1deg) }
}
@keyframes emojiPop{
  from{ transform:scale(.55); opacity:.45 }
  to{ transform:scale(1); opacity:1 }
}
.chat-emoji{
  display:inline-block; width:1.75em; height:1.75em; vertical-align:-.5em;
  object-fit:contain; animation:emojiPop .34s cubic-bezier(.2,.9,.3,1.35) both;
}
.link-preview{
  display:flex; gap:12px; align-items:stretch; margin-bottom:0;
  background:var(--card); border:1px solid var(--line-strong); border-radius:12px;
  box-shadow:0 14px 40px rgba(0,0,0,.35); overflow:hidden; max-width:min(560px, 100%);
}
.link-preview img.lp-thumb{
  width:112px; min-height:86px; object-fit:cover; flex-shrink:0;
  background:var(--bg-alt);
}
.link-preview .lp-body{ flex:1; min-width:0; padding:10px 4px 10px 0 }
.link-preview .lp-body b{
  display:block; font-size:13.5px; line-height:1.4; margin-bottom:4px;
  overflow:hidden; text-overflow:ellipsis; white-space:nowrap;
}
.link-preview .lp-body span{
  display:block; font-size:12px; line-height:1.5; color:var(--ink-dim);
  overflow:hidden; display:-webkit-box; -webkit-box-orient:vertical;
  -webkit-line-clamp:2;
}
.link-preview .lp-body .lp-host{
  margin-top:5px; font-family:'JetBrains Mono',monospace; font-size:10.5px;
  color:var(--ink-dim); overflow:hidden; text-overflow:ellipsis; white-space:nowrap;
}
.link-preview .lp-close{
  align-self:center; flex-shrink:0; margin-right:6px;
  background:none; border:none; color:var(--ink-dim); cursor:pointer;
  font-size:15px; line-height:1; padding:4px 6px; border-radius:6px;
}
.link-preview .lp-close:hover{ color:var(--gold) }
.link-preview.is-loading .lp-body{ display:flex; flex-direction:column; justify-content:center; gap:6px }
.link-preview.is-loading .lp-skel{
  height:12px; border-radius:5px; background:linear-gradient(90deg, var(--bg-alt), var(--line), var(--bg-alt));
  background-size:200% 100%; animation:lpShimmer 1.2s infinite; width:70%;
}
.link-preview.is-loading .lp-skel:nth-child(2){ width:45% }
@keyframes lpShimmer{ from{ background-position:200% 0 } to{ background-position:-200% 0 } }
@media (prefers-reduced-motion: reduce){
  .link-preview.is-loading .lp-skel{ animation:none }
  .emoji-panel .em,.emoji-panel .em img,.chat-emoji,.compose-emoji{ animation:none; transition:none }
}

@media (max-width:839px){
  .link-preview img.lp-thumb{ width:88px; min-height:72px }
  .emoji-panel{ grid-template-columns:repeat(5, 44px); gap:5px; padding:10px }
  .emoji-panel .em{ width:44px; height:44px }
}

/* ---- STAŁA WYSOKOŚĆ: przewija się tylko środek karty ----
 * html/body są zamknięte w wysokości okna, a karta modalu wypełnia je
 * dokładnie. W środku przewijają się TYLKO dwie rzeczy: lista rozmów i treść
 * wątku. Pole pisania oraz kropki „pisze…" stoją poza przewijanym obszarem,
 * więc zawsze są na dole karty — jak w zwykłym komunikatorze.
 *
 * `grid-template-rows:minmax(0,1fr)` jest tu kluczowe: bez niego wiersz
 * grida rósłby do wysokości treści (lista 40 rozmów albo długa historia) i
 * wystawałby poza kartę, której `overflow:hidden` po prostu by przyciął —
 * zamiast przewijania użytkownik dostałby uciętą listę. `minmax(0,1fr)`
 * wymusza wiersz równy dostępnej wysokości, a `overflow:hidden` na kolumnie
 * pilnuje, że reszta nie wychodzi poza przydzielony prostokąt.
 */
html, body{ height:100%; overflow:hidden }
#panelMsgs .msg-grid{ grid-template-rows:minmax(0,1fr) }
#panelMsgs .msg-grid > div{ min-height:0; overflow:hidden }
#panelMsgs .msg-list{ height:100%; overflow-y:auto; overflow-x:hidden }
#panelMsgs .thread{ min-height:0 }
#panelMsgs .typing-row,
#panelMsgs .thread-form{ flex-shrink:0 }

/* telefon: karta na pełny ekran — bez marginesów tła i zaokrągleń */
@media (max-width:640px){
  .wrap{ padding:0; height:100svh; max-height:100svh; overscroll-behavior:none; -webkit-overflow-scrolling:touch }
  .msg-modal{ border:none; border-radius:0; box-shadow:none; height:100svh; max-height:100svh; position:fixed; inset:0 }
  .msg-modal header.top{ padding:12px 16px; position:sticky; top:0; z-index:40; background:var(--card) }
  .msg-tools{ top:12px; right:16px }
  .msg-modal main{ padding:14px; flex:1 1 auto; min-height:0 }
  html, body{ overscroll-behavior:none; height:100svh; overflow:hidden }
  #panelMsgs .thread-body{ overscroll-behavior:contain }
}
</style>
</head>
<body>

<div class="wrap">
  <div class="msg-modal">
    <header class="top">
      <div class="site-brand">
        <a class="wordmark" href="<?= zpn_h(zpn_path('index.php')) ?>">z<span>mogilna</span><i class="tld">.pl</i></a>
        <div class="coords">wiadomości</div>
      </div>
      <div class="top-actions">
        <button class="round-btn" id="themeToggle" type="button" aria-label="Przełącz tryb jasny/ciemny" title="Przełącz tryb jasny/ciemny">
          <svg class="icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
          <svg class="icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>
        </button>
        <a class="round-btn" href="<?= zpn_h(zpn_path('index.php')) ?>" aria-label="Strona główna" title="Strona główna">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5L12 3l9 7.5"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/></svg>
        </a>
        <a class="round-btn" href="<?= zpn_h(zpn_path('panel.php')) ?>" aria-label="Twoje konto" title="Panel konta">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        </a>
      </div>
      <div class="msg-tools">
        <button class="round-btn" id="newConv" type="button" aria-label="Nowa rozmowa" title="Nowa rozmowa">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L18 10l-4-4L4 16v4Z"/><path d="M13.5 6.5 17.5 10.5"/></svg>
        </button>
        <button class="round-btn" id="msgClose" type="button" aria-label="Zamknij komunikator" title="Zamknij komunikator">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
        </button>
      </div>
    </header>

    <main>
      <!-- =================================================== WIADOMOŚCI -->
      <section class="panel" id="panelMsgs" role="tabpanel">
        <div class="msg-grid<?= $composePartner !== null ? ' has-thread' : '' ?>" id="msgGrid">
          <div>
            <div class="msg-list" id="threadList"></div>
          </div>
          <?php /*
            * Wątek otwarty z profilu (?to=<id>) renderujemy już w PHP, a nie dopiero
            * w JS. Dzięki temu pole do pisania jest widoczne w pierwszym HTML —
            * bez zależności od skryptu i bez mignięcia pustego ekranu.
            */ ?>
          <div class="thread" id="threadBox"<?= $composePartner === null ? ' hidden' : '' ?>>
            <div class="thread-head">
              <span class="msg-av-wrap">
                <span class="msg-av" id="threadAv"><?php
                $composeCard = $composePartner !== null
                    ? zm_social_user_card($pdo, $composePartner)
                    : null;
                if ($composeCard !== null && $composeCard['avatar'] !== '') {
                    echo '<img src="' . zpn_h($composeCard['avatar']) . '" alt="">';
                } elseif ($composeCard !== null) {
                    $parts = preg_split('~\s+~', trim($composeCard['name']), -1, PREG_SPLIT_NO_EMPTY);
                    echo zpn_h(mb_strtoupper(count($parts) >= 2
                        ? mb_substr($parts[0], 0, 1) . mb_substr($parts[count($parts) - 1], 0, 1)
                        : mb_substr($parts[0] ?? '?', 0, 2)));
                }
              ?></span>
                <span class="av-dot" id="threadAvDot"<?= ($composeCard === null || !$composeCard['online']) ? ' hidden' : '' ?>></span>
              </span>
              <div class="thread-who">
                <b id="threadName"><?= $composeCard !== null ? zpn_h($composeCard['name']) : '—' ?></b>
                <a id="threadProfile" href="<?= $composeCard !== null ? zpn_h($composeCard['url']) : '#' ?>"
                   <?= ($composeCard === null || $composeCard['url'] === '') ? 'hidden ' : '' ?>>profil</a>
              </div>
              <span class="msg-typing-label" id="threadTypingLabel" hidden>pisze…</span>
              <button class="icon-btn thread-clear" type="button" id="threadClear" title="Wyczyść rozmowę i zniknie też po drugiej stronie">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/></svg>
              </button>
              <button class="icon-btn thread-block" type="button" id="threadBlock" title="Zablokuj — rozmowa zniknie z listy">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
              </button>
              <button class="icon-btn thread-back" type="button" id="threadBack" title="Wróć do listy rozmów">←</button>
            </div>
            <div class="thread-body" id="threadBody"><?php
              if ($composePartner !== null) {
                  // Zaślepka ma własny znacznik danych: JS usuwa ją przy pierwszej
                  // prawdziwej wiadomości, także tej, która dojdzie „na żywo".
                  if (!$composeItems) {
                      echo '<div class="msg-row-item is-empty" data-empty-for="'
                          . (int) $composePartner['id'] . '">'
                          . '<div class="bubble is-them">To jest początek Waszej rozmowy'
                          . ' — napisz pierwszą wiadomość.</div></div>';
                  } else {
                      foreach ($composeItems as $m) {
                          $mine = !empty($m['mine']);
                          $cls  = $mine ? 'is-mine' : 'is-them';
                          // Awatar tylko przy cudzych wiadomościach — własnych nie
                          // trzeba rozpoznawać, a bańka i tak je odróżnia.
                          $av = $mine ? '' :
                              '<span class="msg-av">'
                              . zpn_h(mb_strtoupper(mb_substr((string) ($composeCard['name'] ?? '?'), 0, 2)))
                              . '</span>';
                          echo '<div class="msg-row-item ' . $cls . '" data-mid="'
                             . (int) $m['id'] . '">'
                             . $av
                             . '<div class="bubble ' . $cls . '">'
                              . '<span class="text">' . zpn_linkify(zpn_emojify(zpn_h((string) $m['body']))) . '</span>'
                             . '<time>' . zpn_h(date('H:i', (int) ($m['ts'] / 1000)))
                             . ($mine ? ' <span class="state">' . (!empty($m['read']) ? '✓✓' : '✓') . '</span>' : '')
                             . '</time></div></div>';
                      }
                  }
              }
            ?></div>
            <?php /* Trzy kropki — pojawiają się, gdy rozmówca pisze (patrz social-api.php
                     action=typing). Poniżej wątku, nie wewnątrz przewijanej listy,
                     żeby kropki nie uciekały przy nowych wiadomościach. */ ?>
            <div class="typing-row" id="threadTyping" hidden>
              <span class="msg-av" id="threadTypingAv">…</span>
              <span class="typing-bubble" aria-label="Rozmówca pisze wiadomość"><i></i><i></i><i></i></span>
            </div>
            <form class="thread-form" id="threadForm">
              <?php /*
                * Bez `maxlength` — limit długości został zdjęty. Gdyby kiedyś
                * wrócił, musiałby być spójny z typem `messages.body`
                * (MEDIUMTEXT, ~16 MB), a nie z magiczną liczbą w HTML-u.
                */ ?>
              <div class="chat-extras" id="chatExtras">
                <?php /* Karta podglądu linka — wypełnia ją JS po wklejeniu adresu. */ ?>
                <div class="link-preview" id="linkPanel" hidden></div>
                <div class="emoji-panel" id="emojiPanel" hidden></div>
              </div>
              <button class="emoji-btn" type="button" id="emojiBtn" title="Emotikony" aria-label="Emotikony">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>
              </button>
              <div id="threadInput" class="thread-input" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Treść wiadomości" data-placeholder="Napisz wiadomość…"></div>
              <button class="btn" type="submit" id="threadSend">wyślij</button>
            </form>
          </div>
        </div>
      </section>

    </main>

    <!-- ============================================== NOWA ROZMOWA -->
    <?php /* Nakładka wyboru rozmówcy: lista wszystkich zarejestrowanych osób
             (patrz social-api.php action=directory). Otwiera ją ikona dymka
             w górnym pasku, wiersz otwiera rozmowę z wybraną osobą. */ ?>
    <div class="conv-picker" id="convPicker" hidden>
      <div class="conv-card" role="dialog" aria-modal="true" aria-label="Nowa rozmowa">
        <header class="conv-head">
          <b>Nowa rozmowa</b>
          <button class="icon-btn conv-close" type="button" id="convClose" aria-label="Zamknij wybór rozmówcy" title="Zamknij">✕</button>
        </header>
        <div class="conv-search">
          <input type="search" id="convSearch" placeholder="Szukaj osoby (nazwa lub login)…" autocomplete="off" spellcheck="false">
        </div>
        <div class="conv-list" id="convList"></div>
      </div>
    </div>
  </div>
</div>

<div class="toast" id="toast"></div>

<script>
(function(){
  'use strict';

  const API   = <?= json_encode(zpn_path('social-api.php')) ?>;
  const CSRF  = <?= json_encode(zm_csrf_token()) ?>;
  const EMOJI_BASE = <?= json_encode(zpn_path('emotki')) ?>;
  const EMOJI_IDS = Array.from({ length:20 }, (_, i) => 'e' + String(i + 1).padStart(2, '0'));

  // stan początkowy z serwera — dzięki niemu lista jest widoczna od razu,
  // a pierwsze odpytywanie API tylko potwierdza to, co już widać
  const state = {
    messages:   <?= (int) $initialMessages ?>,
    threads:    <?= zm_js_json($initialThreads) ?>,
    // wątek otwarty z profilu (?to=<id>) — gotowy do renderowania przy starcie
    threadWith: <?= $composePartner !== null ? (int) $composePartner['id'] : 0 ?>,
    // karta rozmówcy — potrzebna do awatarów doklejanych wiadomości „na żywo"
    partner:    null,
    // numer ostatniej wczytanej wiadomości; odpytywanie prosi tylko o to, co
    // ma numer większy, więc nic się nie dubluje
    cursor:     0,
    // numery kont, które w tej chwili do nas piszą
    typing:     [],
  };

  // Dane wstępnego wątku trzymamy poza `state`, bo `state` dostaje potem
  // odpowiedzi z API i nadpisałby je przy pierwszym odświeżeniu listy rozmów.
  const COMPOSE = {
    partner: <?= $composePartner !== null
        ? zm_js_json(zm_social_user_card($pdo, $composePartner))
        : 'null' ?>,
    items: <?= zm_js_json($composeItems) ?>,
    error: <?= zm_js_json($composeError) ?>,
  };

  const el = id => document.getElementById(id);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

  let toastTimer = null;
  function toast(msg){
    const t = el('toast');
    t.textContent = msg;
    t.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => t.classList.remove('show'), 3000);
  }

  /*
   * Odczyt z API (GET). Zwraca dane albo null — błąd jest już pokazany.
   *
   * `opts.silent` wycisza komunikaty: odpytywanie w tle co 3 s nie może
   * zasypywać użytkownika identycznym toastem przy każdym zawodzeniu.
   */
  async function read(action, params, opts){
    const quiet = !!(opts && opts.silent);
    const q = new URLSearchParams(params || {});
    q.set('action', action);
    try{
      const res = await fetch(API + '?' + q.toString(), { credentials:'include' });
      const d = await res.json().catch(() => null);
      if(res.status === 401){ if(!quiet) toast('Sesja wygasła — zaloguj się ponownie.'); return null; }
      if(!res.ok || !d || d.error){ if(!quiet) toast((d && d.message) || 'Nie udało się pobrać danych.'); return null; }
      return d;
    }catch(_){ if(!quiet) toast('Brak połączenia z serwerem.'); return null; }
  }

  /** Zapis przez API (POST). Zwraca dane albo null — błąd jest już pokazany. */
  async function write(action, payload, opts){
    const quiet = !!(opts && opts.silent);
    try{
      const res = await fetch(API, {
        method:'POST', credentials:'include',
        headers:{ 'Content-Type':'application/json' },
        body: JSON.stringify(Object.assign({ action, csrf: CSRF }, payload || {})),
        // przy zamykaniu zakładki przeglądarka ubija zwykłe żądanie w locie,
        // więc gaszenie „piszę" nigdy by nie dotarło — keepalive pozwala je dokończyć
        keepalive: !!(opts && opts.keepalive)
      });
      const d = await res.json().catch(() => null);
      if(res.status === 401){ if(!quiet) toast('Sesja wygasła — zaloguj się ponownie.'); return null; }
      if(!res.ok || !d || d.error){
        if(!quiet) toast((d && d.message) || 'Nie udało się zapisać.');
        return null;
      }
      return d;
    }catch(_){ if(!quiet) toast('Brak połączenia z serwerem.'); return null; }
  }

  /* Czas w formacie „3 min temu" / „wczoraj 14:20" — ten sam język co reszta
     serwisu. Formatowanie jest lokalne, a dokładny znacznik czasu (ms)
     dostajemy z API. */
  function when(ts){
    const ms = Number(ts) || 0;
    if(ms <= 0) return '';
    const d = new Date(ms);
    const diff = Math.floor((Date.now() - ms) / 1000);
    if(diff < 60)      return 'przed chwilą';
    if(diff < 3600)    return Math.floor(diff / 60) + ' min temu';
    if(diff < 86400)   return Math.floor(diff / 3600) + ' godz. temu';
    if(diff < 172800)  return 'wczoraj ' + d.toTimeString().slice(0,5);
    return d.toLocaleDateString('pl-PL', { day:'2-digit', month:'2-digit' })
         + ' ' + d.toTimeString().slice(0,5);
  }
  function clock(ts){
    try{ return new Date(Number(ts) || 0).toLocaleTimeString('pl-PL', { hour:'2-digit', minute:'2-digit' }); }
    catch(_){ return ''; }
  }
  /* Ikony typów powiadomień (ICONS/icon) usunięte — ta strona to wyłącznie
     komunikator, lista powiadomień żyje na powiadomienia.php. */

  /** Inicjały awatara, gdy konto nie ma zdjęcia. */
  function initials(name){
    const parts = String(name || '?').trim().split(/\s+/).filter(Boolean);
    if(parts.length >= 2) return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
    return (parts[0] || '?').slice(0, 2).toUpperCase();
  }

  /* avatarHtml() i notifHref() usunięte — rysowały listę powiadomień,
     która na tej stronie nie istnieje. */

  /* ------------------------------------------------------- RENDEROWANIE */

  /**
   * Plakietki na zakładkach.
   *
   * Na tej stronie NIE ma zakładek (to wyłącznie komunikator), więc oba
   * elementy mogą nie istnieć — bez tego guardu `syncCounts()` rzuciłby
   * TypeError przy każdej odpowiedzi `counters` i reszta odświeżania
   * (lista rozmów, kropki „pisze") przestałaby działać.
   */
  function syncCounts(){
    const nb = el('tabNotifCount');
    if(nb){
      nb.textContent = state.unread || 0;
      nb.hidden = !state.unread || state.unread <= 0;
    }
    const mb = el('tabMsgCount');
    if(mb){
      mb.textContent = state.messages;
      mb.hidden = state.messages <= 0;
    }
  }

  /* renderNotifs()/markRead() i nasłuchy listy powiadomień usunięte —
     na tej stronie nie ma elementu #notifList. */

  /*
 * Podpis tego, co jest obecnie wymalowane na liście rozmów.
 *
 * Odpytywanie co 5 s prawie zawsze zwraca dokładnie te same dane — nowa
 * wiadomość w czyjejś rozmowie to wyjątek, nie reguła. Bez tego sprawdzenia
 * `innerHTML` byłby przebudowywany ~12 razy na minutę za każdym razem od zera,
 * co gubi pozycję przewijania, mruga podświetleniem `find-in-page` i resetuje
 * `:hover` dokładnie wtedy, gdy użytkownik czyta. Przebudowujemy tylko wtedy,
 * gdy coś faktycznie się zmieniło.
 */
let threadsSignature = '';

  function renderThreads(){
    const box = el('threadList');
    // stan listy trzymamy zawsze tablica — `renderThreads` wolane jest tez
    // z podgladu na żywo, wiec jeden dziwny odpowiedź nie moze wywrocic reszty
    if(!Array.isArray(state.threads)) state.threads = [];

    const signature = JSON.stringify([
      state.threadWith,
      state.typing,
      state.threads.map(t => [t.id, t.unread, t.lastTs, t.lastBody, t.banned, t.name, t.avatar, t.online])
    ]);
    if(signature === threadsSignature) return;
    threadsSignature = signature;

    if(!state.threads.length){
      box.innerHTML = '<div class="empty-state"><b>Brak rozmów</b>'
        + 'Wybierz „nowa rozmowa” w górnym pasku, żeby napisać do dowolnej zarejestrowanej osoby'
        + ' — albo wejdź na czyjś profil i użyj tam przycisku „Napisz wiadomość”.</div>';
      return;
    }

    // przy przebudowie zachowujemy pozycję przewijania — lista musi zostać
    // tam, gdzie użytkownik ją zostawił, nawet gdy zmienił się podgląd
    const keepScroll = box.scrollTop;
    box.innerHTML = state.threads.map(t => {
      const onl = t.online ? '<span class="av-dot"></span>' : '';
      const av = t.avatar
        ? '<span class="msg-av"><img src="' + esc(t.avatar) + '" alt="" loading="lazy"></span>'
        : '<span class="msg-av">' + esc(initials(t.name)) + '</span>';
      // wiersz rozmówcy, który w tej chwili do nas pisze, pokazuje „pisze…"
      // zamiast podglądu ostatniej wiadomości — od razu widać, że coś się
      // dzieje, bez otwierania wątku
      const writing = state.typing.map(Number).indexOf(Number(t.id)) !== -1;
      const preview = writing
        ? '<span class="msg-last is-typing">pisze…</span>'
        : '<span class="msg-last">' + esc(t.banned ? '[konto zbanowane]' : t.lastBody) + '</span>';
      return '<button class="msg-row' + (state.threadWith === t.id ? ' is-on' : '') + (t.unread > 0 ? ' unread' : '') + '" type="button" data-id="' + t.id + '">'
          + '<span class="msg-av-wrap">' + av + onl + '</span>'
          + '<span class="msg-info">'
            + '<span class="msg-name"><b>' + esc(t.name) + '</b><time>' + esc(when(t.lastTs)) + '</time></span>'
            + preview
          + '</span>'
        + '</button>';
    }).join('');
    box.scrollTop = keepScroll;
  }

  /* ------------------------------------------------- WIADOMOŚCI: BUBBLE */

  /**
   * Jeden wiersz wiadomości: awatar po LEWEJ stronie obok treści (dla wiadomości
   * cudzych) albo po prawej (dla własnych) i sama bańka.
   *
   * Dlaczego wiersz, a nie sama bańka przyciągnięta do krawędzi: dzięki
   * `min-width: 0` w CSS bardzo długa wiadomość zawija się w szerokości
   * kolumny. Bez tego flex potraktowałby ją jako element o minimalnej
   * szerokości równej treści i przy poziomym scrollu wyskakiwałby suwak.
   */
  function bubbleHtml(m, partnerName){
    const mine = !!m.mine;
    const cls  = mine ? 'is-mine' : 'is-them';
    const av   = mine ? ''
      : '<span class="msg-av">' + esc(initials(partnerName)) + '</span>';
    const flag = mine ? ' <span class="state">' + (m.read ? '✓✓' : '✓') + '</span>' : '';
    return '<div class="msg-row-item ' + cls + '" data-mid="' + Number(m.id || 0) + '">'
      + av
      + '<div class="bubble ' + cls + '">'
        + '<span class="text">' + linkify(emojify(esc(m.body))) + '</span>'
        + '<time>' + esc(clock(m.ts)) + flag + '</time>'
      + '</div>'
    + '</div>';
  }

  function emojify(html){
    return html.replace(/:e(\d{2}):/g, (all, num) => {
      const id = 'e' + num;
      if(!EMOJI_IDS.includes(id)) return all;
      const label = 'Emotka ' + Number(num);
      return '<img class="chat-emoji" src="' + esc(EMOJI_BASE + '/' + id + '.png')
           + '" alt="' + esc(label) + '" title="' + esc(label) + '">';
    });
  }

  /** Zamienia adresy http(s) w treści (już zescape'owanej) na klikalne linki. */
  function linkify(html){
    return html.replace(/(https?:\/\/[^\s<>"']+)/g, m => {
      let url = m, tail = '';
      const cut = m.match(/[.,;:!?)\x5d\x7d]+$/);
      if(cut){ tail = cut[0]; url = m.slice(0, -tail.length); }
      const href = url.replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>')
                      .replace(/&quot;/g, '"').replace(/&#39;/g, "'");
      return '<a href="' + esc(href) + '" target="_blank" rel="noopener noreferrer nofollow">'
        + url + '</a>' + tail;
    });
  }

  /**
   * Przycinanie długich wiadomości.
   *
   * `-webkit-line-clamp` ucina wizualnie, ale nie mówi nam, CZY coś zostało
   * ucięte — więc na ślepo przycinalibyśmy nawet krótkie. Dlatego najpierw
   * mierzymy pełną wysokość treści i dokładamy przycisk dopiero wtedy, gdy
   * tekst faktycznie przekracza limit (6 linii).
   *
   * Pomiar jest oznaczany w `dataset`, więc każdy bąbelek sprawdzamy raz —
   * także ten doklejony na żywo.
   */
  const CLAMP_LINES = 6;
  function clampBubbles(scope){
    scope.querySelectorAll('.bubble .text').forEach(text => {
      if(text.dataset.clampChecked) return;
      text.dataset.clampChecked = '1';

      const bubble = text.closest('.bubble');
      if(!bubble) return;
      // pomiar w stanie rozwiniętym — inaczej zmierzylibyśmy sam przycinek
      bubble.classList.remove('is-clamped', 'is-open');

      let line = parseFloat(getComputedStyle(text).lineHeight);
      if(!line || isNaN(line)) line = 20;
      if(text.scrollHeight <= line * CLAMP_LINES + 2) return; // mieści się — nie ruszamy

      bubble.classList.add('is-clamped');
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'bubble-toggle';
      btn.textContent = 'pokaż więcej';
      btn.addEventListener('click', () => {
        const open = bubble.classList.toggle('is-open');
        bubble.classList.toggle('is-clamped', !open);
        btn.textContent = open ? 'pokaż mniej' : 'pokaż więcej';
      });
      bubble.appendChild(btn);
    });
  }

  /** Czy użytkownik jest na dole listy (60 px tolerancji na skok wiersza). */
  function atBottom(node){
    return node.scrollHeight - node.scrollTop - node.clientHeight < 60;
  }

  /**
   * Przewijamy w dół tylko wtedy, gdy użytkownik już tam był.
   *
   * Bez tego warunku wiadomość, która dojdzie w trakcie czytania starszej,
   * przeskoczyłaby mu zdanie i trzeba by było wracać do góry.
   */
  function scrollThread(force){
    const body = el('threadBody');
    if(!body) return;
    if(force || atBottom(body)) body.scrollTop = body.scrollHeight;
  }
  function scrollToBottom(node){
    if(!node) return;
    // Po focusie na mobile i powiększeniu przeglądarka może "skoczyć"; celujemy na dół bez animacji.
    node.scrollTop = node.scrollHeight;
  }

  /**
   * Dokleja nowe wiadomości do otwartego wątku.
   * Zwraca true, gdy coś doszło — wtedy warto odświeżyć listę rozmów.
   */
function appendBubbles(items){
    if(!items || !items.length) return false;
    const body = el('threadBody');

    /*
     * Deduplikacja po numerze wiadomości.
     *
     * Ten sam numer może dolecieć dwiema drogą: echo własnej wysyłki (doklejamy
     * ją od razu, bez czekania na odpytywanie) oraz odpowiedź `action=new`,
     * bo kursor jeszcze nie wskazuje za nią. Bez tego filtra każda wysłana
     * wiadomość pojawiałaby się w bąbelkach dwa razy.
     *
     * Poleceniem `querySelector` po atrybucie szukamy tylko w DOM, więc koszt
     * jest proporcjonalny do liczby faktycznie nowych pozycji, a nie do
     * długości wątku.
     */
    const fresh = items.filter(m => {
      const id = Number(m.id || 0);
      return !(id && body.querySelector('[data-mid="' + id + '"]'));
    });
    if(!fresh.length) return false;

    const stick = atBottom(body);

    body.insertAdjacentHTML('beforeend',
      fresh.map(m => bubbleHtml(m, state.partner && state.partner.name)).join(''));

    // zaślepka znika przy pierwszej prawdziwej wiadomości
    const empty = body.querySelector('[data-empty-for]');
    if(empty) empty.remove();

    clampBubbles(body);
    // `stick` policzono PRZED wstawieniem, więc przewijamy na pewność: ponowne
    // sprawdzenie `atBottom()` po doklejeniu zawsze dałoby fałsz, bo lista zdążyła
    // już urosnąć i odległość od dołu przekroczyła próg — wiadomość wylądowałaby
    // pod zawijakiem, a widok zostałby w miejscu.
    if(stick) scrollToBottom(body);
    return true;
  }

  /**
   * Przesuwa kursor odpytywania do najwyższego widzianego numeru.
   *
   * Wyłącznie w górę: gdyby kursor cofnął się za którąś wiadomość, odpytywanie
   * wracałoby po nią w nieskończoność. `max` zamiast ślepego przypisania, bo
   * serwer może nadać numer WIĘKSZY niż to, co zdążyło dolecieć do nas — wtedy
   * nadrobienie różnicy byłoby zgubieniem wiadomości.
   */
  function advanceCursor(...ids){
    for(const raw of ids){
      const id = Number(raw || 0);
      if(id > state.cursor) state.cursor = id;
    }
  }

  /** Przewija wątek na sam dół, bez pytania, czy użytkownik tam był. */
  function scrollToBottom(node){
    node.scrollTop = node.scrollHeight;
  }
/* ------------------------------------------------------- WIADOMOŚCI „NA ŻYWO” */

  /*
   * Trzy kropki „pisze…".
   *
   * Działa symetrycznie: wysyłamy swój stan (`typing_start`) i odbieramy cudzy
   * z każdym odczytem wątku. Zapis po stronie serwera wygasa sam po 6 s
   * (ZM_TYPING_TTL_MS), więc przerwanie pisania w połowie zdania nie zostawia
   * zawieszonych kropek — znikną przy następnym odczycie.
   *
   * Nie polegamy na zdarzeniu „przerwał pisanie”, którego przeglądarki
   * standardowo nie dają. Zamiast tego gasimy sygnał własnym licznikiem: jeśli
   * przez 4 s nie było nowego naciśnięcia, wysyłamy `typing_stop`.
   */
  const TYPING_THROTTLE_MS = 1500;   // nie częściej niż raz na 1,5 s
  const TYPING_IDLE_MS = 4000;       // po tylu bez pisania gasimy kropki
  let typingSentAt = 0;
  let typingOn = false;
  let typingIdleTimer = null;

  function signalTyping(){
    if(!state.threadWith || !state.partner) return;
    const now = Date.now();
    if(now - typingSentAt >= TYPING_THROTTLE_MS){
      typingSentAt = now;
      typingOn = true;
      // cicho: awaria tej kosmetycznej funkcji nie może zasypywać komunikatami
      write('typing_start', { to: state.threadWith }, { silent:true });
    }
    clearTimeout(typingIdleTimer);
    typingIdleTimer = setTimeout(stopTyping, TYPING_IDLE_MS);
  }

  /**
   * Kończy „pisze…" dla konkretnej rozmowy.
   *
   * `target` ma znaczenie: bez niego zatrzymywaliśmy kropki u rozmówcy, który
   * akurat jest otwarty. Przy opóźnionej odpowiedzi serwera na wysyłkę użytkownik
   * zdążył przejść do innej rozmowy i zacząć pisać, a wygaszony klawisz `Esc`
   * albo wyczyszczone pole po wysłaniu gasiłyby JEGO kropki, zostawiając
   * rozmówcę pierwszego wątku z kropkami na wieki. Domyślnie celujemy w
   * aktualny wątek, żeby wywołania bez argumentu działały jak dotąd.
   */
  function stopTyping(keepalive, target){
    clearTimeout(typingIdleTimer);
    const who = target || state.threadWith;
    if(!typingOn || !who) return;
    typingOn = false;
    write('typing_stop', { to: who }, { silent:true, keepalive: !!keepalive });
  }

  /**
   * Ustawia albo zdejmuje kropki w otwartym wątku.
   *
   * Argument to gotowa odpowiedź na pytanie „czy ROZMÓWCA pisze", a nie
   * lista wszystkich piszących. Dzięki temu serwer odpowiada jednoznacznie
   * (`new` → konkretny rozmówca, `counters` → lista dla wierszy), a my nie
   * musimy po stronie klienta zgadywać, której listy użyć.
   */
  function applyTyping(on){
    const box = el('threadTyping');
    if(box) box.hidden = !on;
    const lbl = el('threadTypingLabel');
    if(lbl) lbl.hidden = !on;
  }

  /** Czy dana osoba jest w globalnej liście „pisze". */
  function isTypingToMe(id){
    return Array.isArray(state.typing)
      && state.typing.map(Number).indexOf(Number(id)) !== -1;
  }

  /* --------------------------------------------------------- ODPYTYWANIE */

  /*
   * Odpytywanie zamiast WebSocketów.
   *
   * Serwer to zwykły PHP bez kanału push, więc „na żywo" realizujemy krótkim
   * pytaniem co 3 s. Wymaga to tylko odczytu po jednym numerze kursora, więc
   * koszt jest stały — nie rośnie z długością rozmowy.
   *
   * Gdy karta jest ukryta, nie odpytujemy wcale: przeglądarka i tak wstrzymuje
   * odpytywanie w tle, a po powrocie robimy jedno natychmiastowe odświeżenie.
   */
  const POLL_THREAD_MS = 3000;
  const POLL_COUNTERS_MS = 5000;
  let pollBusy = false;
  let lastCountersAt = 0;

  /*
   * Wyciszenie odpytywania po błędach.
   *
   * Bez tego klient odłączony od sieci dalej waliłby w serwer co 3 s i co 5 s
   * bez końca — bez żadnej informacji dla użytkownika, że nic się nie dzieje.
   * Trzymamy licznik nieudanych prób i odraczamy kolejne odpytywanie
   * wykładniczo (mnożnik 2), w twardym limicie 60 s. Po udanym odczycie licznik
   * wraca do zera, więc normalne działanie jest natychmiast z powrotem.
   */
  const POLL_BACKOFF_MAX_MS = 60000;
  let pollFailures = 0;
  let pollSkipUntil = 0;

  function pollBackedOff(){
    return Date.now() < pollSkipUntil;
  }

  function notePollFailure(){
    pollFailures = Math.min(pollFailures + 1, 8);
    const delay = Math.min(POLL_THREAD_MS * Math.pow(2, pollFailures - 1), POLL_BACKOFF_MAX_MS);
    pollSkipUntil = Date.now() + delay;
  }

  function notePollSuccess(){
    pollFailures = 0;
    pollSkipUntil = 0;
  }

  /** Świeże wiadomości w otwartym wątku + kropki rozmówcy. */
  async function pollThread(){
    if(pollBusy || !state.threadWith || document.hidden) return;
    if(pollBackedOff()) return;
    pollBusy = true;
    const partner = state.threadWith;
    try{
      const d = await read('new', { user: partner, after: state.cursor }, { silent:true });
      // w międzyczasie użytkownik mógł przejść do innej rozmowy — wtedy
      // odpowiedź jest po prostu nieaktualna i nie ma sensu jejRenderować
      if(state.threadWith !== partner) return;
      // `read()` zwraca `null` zamiast rzucać wyjątkiem, więc bez tego
      // `catch` nigdy by nie zadziałał, a wyciszenie po zerwaniu sieci
      // nigdy nie włączyłoby się i klient waliłby w serwer co 3 s w nieskończoność
      if(!d){ notePollFailure(); return; }
      notePollSuccess();

      if(d.items && d.items.length){
        if(appendBubbles(d.items)){
          // wiadomość w dostrzeżonym wątku od razu przeczytana
          write('message_read', { user: partner }, { silent:true });
        }
        // Kursor przesuwamy ZAWSZE, także gdy wszystko było duplikatem — inaczej
        // `new` wracałoby po te same pozycje w co drugim odczycie w nieskończoność.
        advanceCursor(d.lastId);
        // podgląd na liście rozmów uzupełnia `counters` przy najbliższym tiku
        refreshThreadList();
      }
      applyTyping(!!d.typing);
      markOwnMessagesRead();
    }catch(_){
      notePollFailure();
    }finally{
      pollBusy = false;
    }
  }

  /*
   * Podwójne ptaszki przy własnych wiadomościach.
   *
   * Odpytywanie pyta TYLKO o wiadomości o numerze większym od kursora, więc
   * bąbelka, którym przygasło ✓, nigdy nie wrócą z zaktualizowanym statusem —
   * podwójne ptaszki pojawiałyby się dopiero po zamknięciu i otwarciu wątku.
   * Odczytujemy więc status prosto z bazy przez `message_read`, który zwraca
   * liczbę właśnie oznaczonych, i przerysowujemy tylko własne bąbelki.
   */
  function markOwnMessagesRead(){
    el('threadBody').querySelectorAll('.msg-row-item.is-mine').forEach(row => {
      const flag = row.querySelector('time .state');
      if(flag && flag.textContent === '✓') flag.textContent = '✓✓';
    });
  }

  /** Liczniki i kropki dla rozmów niewidocznych — tu też aktualizujemy listę. */
  async function pollCounters(){
    if(document.hidden || Date.now() - lastCountersAt < POLL_COUNTERS_MS) return;
    lastCountersAt = Date.now();
    const d = await read('counters', {}, { silent:true });
    if(!d){
      notePollFailure();
      return;
    }
    notePollSuccess();

    state.unread = Number(d.unread || 0);
    state.messages = Number(d.messages || 0);
    state.typing = Array.isArray(d.typing) ? d.typing : [];
    syncCounts();
    renderThreads();
    applyTyping(isTypingToMe(state.threadWith));
  }

  /** Odświeża listę rozmów (podgląd + liczniki) — wspólne dla wysyłki i odpytywania. */
  async function refreshThreadList(){
    const list = await read('threads', {}, { silent:true });
    // odpowiedź bez `items` zostawilaby stan w taki sposob, ze kolejne
    // renderThreads() wywalilo by sie na `undefined.map` i lista rozmow przestalaby
    // dzialac do odswiezenia strony — lepiej zostawic poprzedni stan
    if(!list || !Array.isArray(list.items)) return;
    state.threads = list.items;
    state.messages = list.unread;
    renderThreads();
    syncCounts();
  }

  /** Wątek z serwera; `keepInput` nie czyści pola po doklejeniu nowej wiadomości. */
  function renderThreadBox(data){
    el('threadBox').hidden = false;
    el('msgGrid').classList.add('has-thread');

    state.partner = data.partner;
    el('threadName').textContent = data.partner.name;
    const prof = el('threadProfile');
    if(data.partner.url){
      prof.href = data.partner.url;
      prof.hidden = false;
    } else {
      prof.hidden = true;
    }
    el('threadAv').innerHTML = data.partner.avatar
      ? '<img src="' + esc(data.partner.avatar) + '" alt="">'
      : esc(initials(data.partner.name));
    // obecność rozmówcy — sama zielona kropka; tekst odświeżamy z każdą
    // odpowiedzią wątku, bo nie żyje w liście rozmów osobno
    const avDot = el('threadAvDot');
    if(avDot) avDot.hidden = !data.partner.online;

    const body = el('threadBody');
    body.innerHTML = data.items.length
      ? data.items.map(m => bubbleHtml(m, data.partner.name)).join('')
      : '<div class="msg-row-item is-empty" data-empty-for="' + data.partner.id + '">'
        + '<div class="bubble is-them">To jest początek Waszej rozmowy'
        + ' — napisz pierwszą wiadomość.</div></div>';

    clampBubbles(body);
    // kursor startowy: od ostatniej wczytanej pozycji, żeby odpytywanie nie
    // zwróciło nam wiadomości, które już widzimy
    const last = data.items[data.items.length - 1];
    state.cursor = last ? Number(last.id || 0) : 0;

    el('threadTypingAv').textContent = initials(data.partner.name);
    applyTyping(isTypingToMe(data.partner.id));
    scrollThread(true);
  }

  /* renderSettings()/renderBlocked() usunięte — ustawienia powiadomień i lista
     zablokowanych zostały na powiadomienia.php. */

  /* ------------------------------------------------------------- AKCJE UI */

  /* showTab() i nasłuchy zakładek usunięte — komunikator nie ma zakładek:
     #panelMsgs jest widoczny od pierwszego HTML-u, więc nie trzeba nic
     przełączać ani reagować na hash #msgs. */

  /* Nasłuchy powiadomień (notifList / notifReadAll / notifClear / notifMore)
     usunięte — elementów tych na tej stronie nie ma, a próba
     `el('notifList').addEventListener(...)` rzuciłaby TypeError przy starcie
     skryptu i unieruchomiłaby cały komunikator. */

  /* ------------------------------------------------------------ wiadomości */

  /*
 * Numer żądania otwarcia wątku.
 *
 * Otwarcie rozmowy to zapytanie do serwera, a kliknięcie dwóch wierszy pod rząd
 * wysyła dwa zapytania. Bez tego znacznika wolniejsza odpowiedź mogła dolecieć
 * jako druga, nadpisać `state.threadWith` i pokazać wątek innej osoby — a
 * kolejne wysłanie wiadomości poszłoby właśnie do NIEJ, bo `message_send`
 * bierze odbiorcę z `state.threadWith`. Każde nowe kliknięcie unieważnia
 * poprzednie, a odpowiedź sprawdza, czy wciąż jest aktualna.
 */
let threadRequestSeq = 0;

  /** Otwiera wątek: pobiera go z serwera i zaznacza jako przeczytany. */
  /**
   * Otwiera wątek: pobiera go z serwera i zaznacza jako przeczytany.
   *
   * Do historii dokłada się wpis `{msgThread:id}`, żeby działały przyciski
   * „wstecz/dalej" przeglądarki (patrz `closeThreadUI` i `popstate`).
   * `viaHistory` oznacza wywołanie z `popstate` (wstecz/dalej) — wtedy NIE
   * pchamy kolejnego wpisu, bo to zrobiłoby z historii niekończący się stos.
   */
  async function openThread(id, viaHistory){
    const seq = ++threadRequestSeq;
    // gasimy „piszę" u ROZMÓWCY poprzedniej rozmowy, zanim zgubimy o niej wiedzę
    stopTyping();

    const d = await read('thread', { user: id });
    // ktoś kliknął inną rozmowę w międzyczasie — ta odpowiedź jest nieaktualna
    if(!d || seq !== threadRequestSeq) return;

    state.threadWith = id;
    state.messages  = d.unread;

    // zeruj licznik nieprzeczytanych dla tej rozmowy od razu w lisście
    const row = state.threads.find(t => t.id === id);
    if(row) row.unread = 0;

    renderThreadBox(d);
    renderThreads();
    syncCounts();
    el('threadInput').focus();
    if(!viaHistory) history.pushState({ msgThread: id }, '');
  }

  el('threadList').addEventListener('click', e => {
    const row = e.target.closest('.msg-row');
    if(row){ openThread(Number(row.dataset.id)); return; }
  });

  /**
   * Blokada rozmówcy — tylko z nagłówka otwartego wątku.
   *
   * Przycisk siedzi przy rozmówcy (`id="threadBlock"`), a nie na liście:
   * wiersz jest jednym przyciskiem, a przycisku nie wolno zagnieżdżać
   * w przycisku. Po zablokowaniu serwer wyrzuca rozmowę z listy (nie da
   * się do niej pisać), więc żądanie `threads` od razu pokazuje nowy stan.
   * Wątku nie kasujemy z bazy — odblokowanie (karta „Zablokowani" w panelu
   * konta) przywraca go.
   */
  async function toggleBlock(id){
    if(!id) return;
    const wasOpen = state.threadWith === id;
    toast('Zapamiętuję…');
    const d = await write('block_toggle', { user: id });
    if(!d) return;
    toast('Zablokowano — rozmowa zniknęła z listy.');
    if(wasOpen) closeThreadUI();
    await refreshThreadList();
  }

  /**
   * Czyszczenie rozmowy — usuwa wiadomości po OBU stronach.
   *
   * To jedyna operacja, która fizycznie kasuje historię (blokada jej nie
   * dotyka), więc straszakiem jest potwierdzenie. Otwarty wątek zostaje
   * otwarty i pokazuje „początek rozmowy" zamiast starych bąbelków.
   */
  async function clearThread(){
    const id = state.threadWith;
    if(!id) return;
    if(!window.confirm('Wyczyścić całą rozmowę? Zniknie też po drugiej stronie i nie będzie można jej odzyskać.')) return;
    const d = await write('message_clear', { user: id });
    if(!d) return;
    toast('Rozmowa wyczyszczona.');
    const fresh = await read('thread', { user: id }, { silent:true });
    if(fresh && !fresh.error) renderThreadBox(fresh);
    await refreshThreadList();
  }

  el('threadClear').addEventListener('click', clearThread);
  el('threadBlock').addEventListener('click', () => {
    if(state.threadWith) toggleBlock(state.threadWith);
  });

  /** Zamyka wątek i pokazuje listę. Wspólny dla przycisku „wstecz" i `popstate`. */
  function closeThreadUI(){
    stopTyping();                    // nie zostawiamy kropek u rozmówcy
    threadRequestSeq++;              // wstrzymujemy odpowiedź z ewentualnego openThread
    state.threadWith = 0;
    state.cursor = 0;
    state.partner = null;
    el('threadBox').hidden = true;
    el('msgGrid').classList.remove('has-thread');
    applyTyping(false);
    renderThreads();
  }

  el('threadBack').addEventListener('click', () => {
    // Jeśli wątek otwarto kliknięciem z listy, w historii stoi wpis `msgThread`
    // — cofamy się do niego, żeby po przycisku „dalej" przeglądarka pokazała
    // z powrotem ten sam wątek. Bez wpisu (wątek z ?to=) zamykamy wprost.
    if(history.state && Number.isInteger(history.state.msgThread)){
      history.back();
    } else {
      closeThreadUI();
    }
  });

  // Wstecz/dalej przeglądarki: `{msgThread:id}` przywraca wątek, `null` zamyka go.
  window.addEventListener('popstate', () => {
    const id = history.state && Number.isInteger(history.state.msgThread)
      ? history.state.msgThread : 0;
    if(id){
      if(id !== state.threadWith) openThread(id, true);
    } else {
      closeThreadUI();
    }
  });

  /* ------------------------------------------------ NOWA ROZMOWA (wybór osoby) */

  /*
   * Picker rozmówcy: lista WSZYSTKICH zarejestrowanych osób (nie tylko
   * obserwowanych) z wyszukiwarką. Wiersz otwiera rozmowę z wybraną osobą —
   * ta sama ścieżka co klik w listę rozmów (`openThread`), więc wątek,
   * historia i „piszę” działają identycznie.
   *
   * `convSeq` unieważnia spóźnione odpowiedzi: przy szybkim pisaniu kolejne
   * żądania wracają w dowolnej kolejności i bez tego starsza lista mogłaby
   * nadpisać nowszą.
   */
  const convPicker = el('convPicker');
  const convList   = el('convList');
  const convSearch = el('convSearch');
  let convSeq = 0;
  let convTimer = null;

  function convRowHtml(u){
    const av = u.avatar
      ? '<span class="msg-av"><img src="' + esc(u.avatar) + '" alt="" loading="lazy"></span>'
      : '<span class="msg-av">' + esc(initials(u.name)) + '</span>';
    const onl = u.online ? '<span class="av-dot"></span>' : '';
    const sub = u.username
      ? '<span class="msg-last">@' + esc(u.username)
        + (u.isPrivate ? ' · profil prywatny' : '') + '</span>'
      : '';
    return '<button class="msg-row" type="button" data-id="' + Number(u.id) + '">'
      + '<span class="msg-av-wrap">' + av + onl + '</span>'
      + '<span class="msg-info"><span class="msg-name"><b>' + esc(u.name) + '</b></span>'
      + sub + '</span>'
      + '</button>';
  }

  async function loadDirectory(q){
    if(!convList) return;
    const seq = ++convSeq;
    convList.innerHTML = '<div class="conv-note">Ładowanie…</div>';
    const d = await read('directory', { q: q || '', limit: 60 });
    if(seq !== convSeq) return;                  // nowsze żądanie już w drodze
    if(!d){
      convList.innerHTML = '<div class="conv-note">Nie udało się pobrać listy. Spróbuj ponownie.</div>';
      return;
    }
    const items = Array.isArray(d.items) ? d.items : [];
    if(!items.length){
      convList.innerHTML = '<div class="conv-note">'
        + (q ? 'Brak osób pasujących do „' + esc(q) + '”.'
             : 'Nie ma jeszcze innych zarejestrowanych osób.')
        + '</div>';
      return;
    }
    convList.innerHTML = items.map(convRowHtml).join('');
  }

  function openPicker(){
    if(!convPicker) return;
    convPicker.hidden = false;
    if(convSearch) convSearch.value = '';
    convList.innerHTML = '';
    loadDirectory('');
    convSearch.focus();
  }

  function closePicker(){
    if(!convPicker || convPicker.hidden) return;
    convPicker.hidden = true;
    convSeq++;                                   // unieważniamy spóźnioną odpowiedź
  }

  const newConvBtn = el('newConv');
  if(newConvBtn) newConvBtn.addEventListener('click', openPicker);
  const convCloseBtn = el('convClose');
  if(convCloseBtn) convCloseBtn.addEventListener('click', closePicker);

  if(convSearch){
    convSearch.addEventListener('input', () => {
      clearTimeout(convTimer);
      convTimer = setTimeout(() => loadDirectory(convSearch.value.trim()), 220);
    });
  }

  if(convList){
    convList.addEventListener('click', e => {
      const row = e.target.closest('.msg-row');
      if(!row) return;
      const id = Number(row.dataset.id);
      closePicker();
      if(id && id !== state.threadWith) openThread(id);
      else { el('threadInput').focus(); }
    });
  }

  // klik przyciemnionego tła zamyka wybór; klik karty w środku — nie
  if(convPicker){
    convPicker.addEventListener('click', e => { if(e.target === convPicker) closePicker(); });
  }

  /*
   * Każde naciśnięcie klawisza zgłasza rozmówcy „piszę".
   *
   * `input` (a nie `keydown`) bo obejmuje też wklejanie i składnię z IME —
   * metodą `keydown` przegapilibyśmy cały chiński/emoji w trakcie pisania.
   */
  el('threadInput').addEventListener('focus', () => {
    setTimeout(() => scrollThread(true), 120);
  });
  el('threadInput').addEventListener('blur', () => {
    setTimeout(() => scrollThread(false), 120);
  });
  el('threadInput').addEventListener('input', () => {
    signalTyping();
  });
  el('threadInput').addEventListener('paste', e => {
    e.preventDefault();
    const text = (e.clipboardData || window.clipboardData).getData('text/plain');
    document.execCommand('insertText', false, text);
  });

  function composerBody(){
    const editor = el('threadInput');
    let out = '';
    const walk = node => {
      if(node.nodeType === Node.TEXT_NODE){ out += node.nodeValue; return; }
      if(node.nodeType !== Node.ELEMENT_NODE) return;
      if(node.dataset && node.dataset.emoji){ out += ':' + node.dataset.emoji + ':'; return; }
      if(node.tagName === 'BR'){ out += '\n'; return; }
      const block = node.tagName === 'DIV' || node.tagName === 'P';
      if(block && out && !out.endsWith('\n')) out += '\n';
      node.childNodes.forEach(walk);
    };
    editor.childNodes.forEach(walk);
    return out.replace(/\u200b/g, '').replace(/\n{3,}/g, '\n\n').trim();
  }

  function composerClear(){
    el('threadInput').innerHTML = '';
  }

  function initEmoji(){
    const panel = el('emojiPanel');
    const btn   = el('emojiBtn');
    panel.innerHTML = EMOJI_IDS.map(id => {
      const label = 'Emotka ' + Number(id.slice(1));
      return '<button class="em" type="button" data-emoji="' + id + '" aria-label="' + esc(label) + '" title="' + esc(label) + '">'
           + '<img src="' + esc(EMOJI_BASE + '/' + id + '.png') + '" alt=""></button>';
    }).join('');

    btn.addEventListener('click', ev => {
      ev.stopPropagation();
      panel.hidden = !panel.hidden;
      btn.classList.toggle('is-on', !panel.hidden);
    });
    panel.addEventListener('click', ev => {
      ev.stopPropagation();
      const b = ev.target.closest('.em');
      if(!b) return;
      const editor = el('threadInput');
      const id = b.dataset.emoji;
      editor.focus();
      const sel = window.getSelection();
      let range;
      if(sel && sel.rangeCount && editor.contains(sel.anchorNode)) range = sel.getRangeAt(0);
      else { range = document.createRange(); range.selectNodeContents(editor); range.collapse(false); }
      range.deleteContents();
      const img = document.createElement('img');
      img.className = 'compose-emoji';
      img.src = EMOJI_BASE + '/' + id + '.png';
      img.dataset.emoji = id;
      img.contentEditable = 'false';
      img.alt = 'Emotka ' + Number(id.slice(1));
      img.title = img.alt;
      const pad = document.createTextNode('\u200b');
      range.insertNode(pad);
      range.insertNode(img);
      range.setStartAfter(pad);
      range.collapse(true);
      sel.removeAllRanges();
      sel.addRange(range);
      editor.dispatchEvent(new Event('input', { bubbles:true }));
      b.classList.remove('just-added');
      void b.offsetWidth;
      b.classList.add('just-added');
      setTimeout(() => b.classList.remove('just-added'), 450);
    });
    document.addEventListener('click', ev => {
      if(panel.hidden) return;
      if(ev.target.closest('#emojiPanel') || ev.target.closest('#emojiBtn')) return;
      panel.hidden = true;
      btn.classList.remove('is-on');
    });
  }

  /* ------------------------------------------------- podgląd linka */
  let lpTimer = null, lpSeq = 0, lpFired = '';

  /** Wyciąga pierwszy sensowny adres www z pola pisania. */
  function lpFind(text){
    const m = String(text || '').match(/https?:\/\/[^\s<>"']+/);
    return m ? m[0].replace(/[.,;:!?)\x5d\x7d]+$/, '') : '';
  }

  function lpReset(){
    clearTimeout(lpTimer);
    lpSeq++;
    lpFired = '';
    const p = el('linkPanel');
    if(!p) return;
    p.hidden = true;
    p.className = 'link-preview';
    p.innerHTML = '';
  }

  function lpShowLoading(){
    const p = el('linkPanel');
    p.hidden = false;
    p.className = 'link-preview is-loading';
    p.innerHTML = '<span class="lp-skel"></span>'
      + '<div class="lp-body"><span class="lp-skel"></span><span class="lp-skel"></span></div>';
  }

  function lpRender(d){
    const p = el('linkPanel');
    p.hidden = false;
    p.className = 'link-preview';
    const title = d && d.title ? String(d.title) : '';
    const desc  = d && d.description ? String(d.description) : '';
    const img   = d && d.image && /^https?:\/\//i.test(String(d.image)) ? String(d.image) : '';
    if(!title && !desc && !img){ lpReset(); return; }

    let host = '';
    try{ host = new URL(d.url || lpFired || 'https://x').host; }catch(_){}

    p.innerHTML = (img ? '<img class="lp-thumb" src="' + esc(img) + '" alt="" loading="lazy">' : '')
      + '<div class="lp-body">'
        + (title ? '<b>' + esc(title) + '</b>' : '')
        + (desc  ? '<span>' + esc(desc) + '</span>' : '')
        + '<span class="lp-host">' + esc(host) + '</span>'
      + '</div>'
      + '<button class="lp-close" type="button" title="Schowaj podgląd" aria-label="Schowaj podgląd">✕</button>';
  }

  /** Debounce po wklejeniu/zmianie treści — wstępne ładowanie karty. */
  function lpSchedule(text){
    clearTimeout(lpTimer);
    const url = lpFind(text);
    if(!url){
      if(lpFired) lpTimer = setTimeout(lpReset, 80);
      return;
    }
    lpTimer = setTimeout(async () => {
      if(url === lpFired) return;
      const seq = ++lpSeq;
      lpFired = url;
      lpShowLoading();
      const d = await write('link_preview', { url }, { silent:true });
      if(seq !== lpSeq) return;          // w międzyczasie wklejono inny adres
      lpRender(d || null);
    }, 850);
  }

  el('linkPanel').addEventListener('click', ev => {
    if(ev.target.closest('.lp-close')) lpReset();
  });

  // wysyłanie z Enterem, Shift+Enter = nowa linia — jak w komunikatorach
  el('threadInput').addEventListener('keydown', e => {
    if(e.key === 'Enter' && !e.shiftKey && !e.isComposing){
      e.preventDefault();
      el('threadForm').requestSubmit();
    }
  });

  /*
   * Odliczanie do końca kary za zbyt szybkie wysyłanie zostało usunięte razem
   * z limitem `min_gap_sec` po stronie serwera. Ten kod nie ma już sensu —
   * gdyby kiedyś wrócił limit odstępu, odliczanie wraca razem z nim, nie
   * wcześniej, bo inaczej blokowałoby przycisk na czas, którego serwer już
   * nie wymaga.
   */

  el('threadForm').addEventListener('submit', async e => {
    e.preventDefault();
    const body  = composerBody();
    if(!body || !state.threadWith) return;

    /*
     * Blokujemy PODWÓJNE wysłanie tej samej treści (Enter + kliknięcie przycisku),
     * ale NIE wyłączamy pola — `disabled` zabrałby focus w trakcie wysyłki i
     * połknąłby naciśnięte klawisze. Użytkownik może dalej pisać następne
     * zdanie, więc pole musi zostać żywe.
     */
    const btn = el('threadSend');
    const partner = state.threadWith;
    btn.disabled = true;
    btn.textContent = 'wysyłanie…';
    const d = await write('message_send', { to: partner, body });
    btn.disabled = false;
    btn.textContent = 'wyślij';
    if(!d) return;

    /*
     * Pole zostawiamy żywe, więc użytkownik mógł w trakcie wysyłki zacząć
     * pisać kolejne zdanie. Czyscimy tylko wtedy, gdy w polu nadal jest dokładnie
     * to, co wysłaliśmy — inaczej skasowalibyśmy świeżo napisany tekst.
     */
    if(composerBody() === body) composerClear();
    lpReset();
    if(!el('emojiPanel').hidden){
      el('emojiPanel').hidden = true;
      el('emojiBtn').classList.remove('is-on');
    }
    // gasimy kropki tego wątku, do którego wysyłaliśmy, a nie tego, który jest
    // otwarty teraz (użytkownik mógł w międzyczasie przejść gdzie indziej)
    stopTyping(false, partner);

    /*
     * Doklejamy własną wiadomość od razu, bez czekania na odpytywanie.
     *
     * Serwer zwraca numer nadanej wiadomości, więc przesuwamy na nim kursor —
     * następne odpytywanie nie zwróci jej drugi raz. `advanceCursor` nigdy nie
     * cofa kursora, a samo `appendBubbles` dodatkowo odsiewa duplikaty po
     * `data-mid`, więc doklejenie i ewentualne echo z odpytywania nie nakładają
     * się na siebie nawet przy wyścigu.
     *
     * Jeśli w międzyczasie użytkownik przełączył rozmowę, bąbelka NIE doklejamy
     * do innego wątku i NIE ruszamy jego kursora — poczeka na odpytywanie.
     */
    if(state.threadWith !== partner) return;
    const mid = Number(d.id || 0);
    appendBubbles([{ id: mid, mine: true, body, ts: d.createdAt || Date.now(), read: false }]);
    advanceCursor(mid);

    // podgląd na liście rozmów — bez czekania na następne odpytywanie
    refreshThreadList();
  });

  /* Zapis ustawień powiadomień i lista zablokowanych (setSave / blockedList)
     usunięte — te elementy żyją na powiadomienia.php. */

  /* ----------------------------------------------------------------- START */
  /* ------------------------------------------------- ZAMYKANIE MODALA */
  // Komunikator to modal na całej stronie: zamyka go krzyżyk w nagłówku,
  // Escape (gdy kursor nie stoi w polu pisania) i kliknięcie w przyciemnione
  // tło wokół karty. Navigacja przez `location.href`, nie history.back() —
  // po otwarciu wątku robimy pushState, więc „wstecz" zamknęłoby tylko
  // rozmowę, a nie całą stronę.
  function closeMessenger(){
    let ref = '';
    try{ ref = document.referrer || ''; }catch(_){}
    let target = 'index.php';
    if(ref){
      try{
        const u = new URL(ref, window.location.href);
        if(u.origin === window.location.origin && !/wiadomosci\.php$/.test(u.pathname)){
          target = u.pathname + u.search + u.hash;
        }
      }catch(_){}
    }
    window.location.href = target;
  }
  const msgCloseBtn = el('msgClose');
  if(msgCloseBtn) msgCloseBtn.addEventListener('click', closeMessenger);

  document.addEventListener('keydown', e => {
    if(e.key !== 'Escape') return;
    // wybór rozmówcy jest nakładką nad wszystkim — zamykamy go pierwszym Esc
    if(convPicker && !convPicker.hidden){ closePicker(); return; }
    // potem panele nad kompozytorem (emotikony, podgląd linka), na końcu modal
    const em = el('emojiPanel'), lp = el('linkPanel');
    if((em && !em.hidden) || (lp && !lp.hidden)){
      if(em) em.hidden = true;
      if(lp) lp.hidden = true;
      return;
    }
    const t = e.target;
    if(t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.isContentEditable)) return;
    closeMessenger();
  });

  const msgWrap = document.querySelector('.wrap');
  if(msgWrap){
    msgWrap.addEventListener('click', e => { if(e.target === msgWrap) closeMessenger(); });
  }

  // tryb jasny/ciemny — ten sam klucz co strona główna i panel, więc przełącznik
  // ustawiony gdziekolwiek działa tutaj bez dodatkowej konfiguracji
  const root = document.documentElement;
  el('themeToggle').addEventListener('click', () => {
    const next = root.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
    root.setAttribute('data-theme', next);
    document.cookie = 'zmogilna-theme=' + next + ';path=/;max-age=31536000;samesite=lax';
  });

  syncCounts();
  initEmoji();

  /*
   * Start: lista rozmów zawsze, wątek otwarty z `?to=<id>` (przycisk
   * „Napisz wiadomość" na profilu prowadzi tutaj).
   *
   * Wątek renderujemy z danych z serwera, więc pole do pisania jest widoczne
   * natychmiast, bez dodatkowego zapytania i bez pustego ekranu. Bez `?to=`
   * strona pokazuje samą listę rozmów — po lewej (desktop) albo na cały
   * ekran (telefon).
   */
  renderThreads();
  if(COMPOSE.partner){
    renderThreadBox({ partner: COMPOSE.partner, items: COMPOSE.items });
    renderThreads();
    el('threadInput').focus();
  } else if(COMPOSE.error){
    toast(COMPOSE.error);
  }

  /*
   * Odpytywanie „na żywo".
   *
   * Jeden licznik dla obu zadań: co POLL_THREAD_MS wątek, co POLL_COUNTERS_MS
   * reszta kart. Osobne odliczanie w każdej funkcji pilnuje, żeby wolne
   * żądanie nie nakładało się na następne.
   */
  setInterval(pollThread, POLL_THREAD_MS);
  setInterval(pollCounters, POLL_COUNTERS_MS);

  /*
   * Powrót na kartę: odpytywanie w tle jest wstrzymywane, więc po powrocie
   * sprawdzamy od razu. Bez tego po pięciu minutach w innej karcie użytkownik
   * patrzyłby na nieaktualny wątek do następnego tiku.
   *
   * Kasujemy też wyciszenie po błędach — powrót na kartę to sygnał, że sieć
   * mogła wrócić, więc nie czekamy do końca backoffu.
   */
  document.addEventListener('visibilitychange', () => {
    if(document.hidden) return;
    lastCountersAt = 0;          // wymuszamy odświeżenie liczników
    pollSkipUntil = 0;
    pollThread();
    pollCounters();
  });

  /*
   * Zamykanie zakładki nie powinno zostawiać „piszę" w zawieszeniu — serwer
   * i tak wyczyściłby to po 6 s, ale bez sensu męczyć serwer przez te 6 s.
   */
  window.addEventListener('pagehide', () => stopTyping(true));
  window.addEventListener('beforeunload', () => stopTyping(true));
})();
</script>
</body>
</html>