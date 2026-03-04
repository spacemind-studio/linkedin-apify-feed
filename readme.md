# LinkedIn Apify Feed (WordPress)

Wtyczka WordPress do wyświetlania ostatnich wpisów z LinkedIn, pobieranych przez APIFY.

## Co robi

- pobiera posty z APIFY (`Actor` lub `Actor Task`),
- cache'uje wyniki (transienty WordPress),
- automatycznie odświeża cache co 12 godzin (WP-Cron),
- wyświetla miniaturki postów (jeśli actor zwraca URL obrazka),
- układa wpisy w responsywny masonry grid,
- wyświetla wpisy przez shortcode,
- pozwala sterować limitem wpisów i czasem cache.

## Struktura

- `linkedin-apify-feed/linkedin-apify-feed.php` - główny plik wtyczki
- `linkedin-apify-feed/assets/linkedin-feed.css` - style frontendu

## Instalacja

1. Skopiuj folder `linkedin-apify-feed` do `wp-content/plugins/`.
2. W panelu WordPress aktywuj wtyczkę **LinkedIn Apify Feed**.
3. Wejdź w: `Ustawienia -> LinkedIn Apify Feed`.
4. Ustaw:
   - `Apify API Token`
   - `Apify source type` (`Actor` albo `Actor Task`)
   - `Apify Actor/Task ID`
   - `Actor input JSON` (tylko dla trybu `Actor`)
   - `Default posts limit`
   - `Cache duration (minutes)`

Przykład dla Twojego linku:
- `source type`: `Actor`
- `Actor/Task ID`: `A3cAPGpwBEG8RJwse`

## Wymagania po stronie APIFY

- Musisz mieć skonfigurowany `Actor` lub `Actor Task`, który zwraca listę postów LinkedIn jako JSON array.
- Wtyczka obsługuje różne popularne nazwy pól, m.in.:
  - tekst: `text`, `postText`, `content`, `description`, `commentary`, `title`
  - link: `url`, `postUrl`, `postLink`, `shareUrl`, `linkedinUrl`
  - data: `postedAtISO`, `timestamp`, `postedAt`, `date`, `createdAt`

## Użycie shortcode

Podstawowo:

```text
[linkedin_feed]
```

Opcje:

```text
[linkedin_feed limit="6" show_date="1" show_link="1" cache_bust="0"]
```

- `limit` - 1..20
- `show_date` - `1/0`, `true/false`, `yes/no`
- `show_link` - `1/0`, `true/false`, `yes/no`
- `cache_bust` - wymusza odświeżenie API (`1` pomija cache)

## Jak działa pobieranie

Wtyczka wywołuje endpoint APIFY:

- dla `Actor Task`: `POST /v2/actor-tasks/{TASK_ID}/run-sync-get-dataset-items`
- dla `Actor`: `POST /v2/acts/{ACTOR_ID}/run-sync-get-dataset-items`

z parametrami m.in. `token`, `clean=true`, `limit`, `desc=true`.

Dodatkowo działa harmonogram `WP-Cron`, który co 12h odświeża cache dla domyślnego limitu wpisów.

## Uwagi praktyczne

- Jeżeli APIFY zwraca inny format pól, można łatwo rozszerzyć mapowanie w metodach:
  - `extract_text()`
  - `extract_url()`
  - `extract_date()`
- Po zmianie ustawień cache jest automatycznie czyszczony.
