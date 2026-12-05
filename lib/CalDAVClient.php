<?php

namespace Slohmaier\CalDAVSuite;

use Sabre\DAV\Client;
use Sabre\VObject;

class CalDAVClient
{
    private Client $client;
    private string $baseUrl;

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }
    private string $username;
    private string $password;
    private ?string $bearerToken = null;

    /** @var array<string, Collection> */
    private array $collections = [];

    public function __construct(string $baseUrl, string $username, string $password, ?string $bearerToken = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->username = $username;
        $this->password = $password;
        $this->bearerToken = $bearerToken;

        if ($bearerToken !== null) {
            // OIDC bearer auth: BearerDAVClient injects the Authorization
            // header in send(), no curl-level auth needed
            $this->client = new BearerDAVClient(['baseUri' => $this->baseUrl], $bearerToken);
        } else {
            $this->client = new Client([
                'baseUri' => $this->baseUrl,
                'userName' => $username,
                'password' => $password,
            ]);
            // Force preemptive Basic auth: otherwise sabre does the 401->retry dance
            // for every request, which breaks keep-alive reuse. With many collections
            // over the Radicale WAN hairpin URL this leads to hundreds of new
            // connections -> the router's hairpin NAT hangs -> 504.
            $this->client->addCurlSetting(CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        }
    }

    /**
     * Authorization header value for the raw-curl parallel REPORT calls.
     */
    private function authHeaderValue(): string
    {
        if ($this->bearerToken !== null) {
            return 'Authorization: Bearer ' . $this->bearerToken;
        }

        return 'Authorization: Basic ' . base64_encode($this->username . ':' . $this->password);
    }

    /**
     * Discover all calendars and task lists from the CalDAV server.
     *
     * @return Collection[]
     */
    public function discover(): array
    {
        $this->collections = [];

        // Step 1: Try direct PROPFIND on baseUrl (works for Radicale)
        $calendars = $this->propfindCollections($this->baseUrl);

        if (!empty($calendars)) {
            $this->collections = $calendars;
            return array_values($this->collections);
        }

        // Step 2: Full discovery via current-user-principal
        $principalUrl = $this->findCurrentUserPrincipal($this->baseUrl);
        if ($principalUrl) {
            $calendarHomeUrl = $this->findCalendarHome($principalUrl);
            if ($calendarHomeUrl) {
                $this->collections = $this->propfindCollections($calendarHomeUrl);
            }
        }

        return array_values($this->collections);
    }

    /**
     * Get all calendars (VEVENT collections).
     *
     * @return Collection[]
     */
    public function getCalendars(): array
    {
        if (empty($this->collections)) {
            $this->discover();
        }
        return array_values(array_filter(
            $this->collections,
            fn (Collection $c) => $c->supportsEvents()
        ));
    }

    /**
     * Get all task lists (VTODO collections).
     *
     * @return Collection[]
     */
    public function getTaskLists(): array
    {
        if (empty($this->collections)) {
            $this->discover();
        }
        return array_values(array_filter(
            $this->collections,
            fn (Collection $c) => $c->supportsTodos()
        ));
    }

    /**
     * Get events from a calendar within a time range.
     *
     * @return CalendarObject[]
     */
    public function getEvents(string $calendarUrl, \DateTimeInterface $start, \DateTimeInterface $end): array
    {
        $body = '<?xml version="1.0" encoding="utf-8" ?>
<C:calendar-query xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">
  <D:prop>
    <D:getetag/>
    <C:calendar-data/>
  </D:prop>
  <C:filter>
    <C:comp-filter name="VCALENDAR">
      <C:comp-filter name="VEVENT">
        <C:time-range start="' . $start->format('Ymd\THis\Z') . '"
                      end="' . $end->format('Ymd\THis\Z') . '"/>
      </C:comp-filter>
    </C:comp-filter>
  </C:filter>
</C:calendar-query>';

        return $this->queryEvents($calendarUrl, $body, $start, $end);
    }

    /**
     * Query and expand recurring events into individual instances.
     * @return CalendarObject[]
     */
    private function queryEvents(string $url, string $body, \DateTimeInterface $start, \DateTimeInterface $end): array
    {
        $response = $this->client->request('REPORT', $url, $body, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Depth' => '1',
        ]);

        if ($response['statusCode'] !== 207) {
            return [];
        }

        return $this->parseQueryResponse($response['body'], $url, $start, $end);
    }

    /**
     * Parses a calendar-query/sync Multistatus response into CalendarObjects.
     *
     * @return array<int, CalendarObject>
     */
    private function parseQueryResponse(string $body, string $url, \DateTimeInterface $start, \DateTimeInterface $end): array
    {
        $objects = [];
        $parsed = $this->client->parseMultiStatus($body);

        foreach ($parsed as $href => $propSet) {
            $calData = $propSet[200]['{urn:ietf:params:xml:ns:caldav}calendar-data'] ?? null;
            $etag = $propSet[200]['{DAV:}getetag'] ?? null;

            if (!$calData) {
                continue;
            }

            try {
                $vcalendar = VObject\Reader::read($calData);
                $fullUrl = $this->resolveUrl($url, $href);
                $etagClean = is_string($etag) ? trim($etag, '"') : null;

                $vevent = $vcalendar->VEVENT ?? null;
                if (!$vevent) {
                    continue;
                }

                if (isset($vevent->RRULE)) {
                    $uid = (string)($vevent->UID ?? '');
                    if (!$uid) {
                        continue;
                    }

                    $it = new VObject\Recur\EventIterator($vcalendar, $uid);
                    $it->fastForward($start);
                    $limit = 200;
                    while ($it->valid() && $it->getDTStart() < $end && $limit-- > 0) {
                        $instance = $it->getEventObject();
                        $objects[] = new CalendarObject(
                            url: $fullUrl,
                            etag: $etagClean,
                            component: $instance,
                            vcalendar: $vcalendar,
                            rawData: $calData,
                        );
                        $it->next();
                    }
                } else {
                    $objects[] = new CalendarObject(
                        url: $fullUrl,
                        etag: $etagClean,
                        component: $vevent,
                        vcalendar: $vcalendar,
                        rawData: $calData,
                    );
                }
            } catch (\Exception $e) {
                continue;
            }
        }

        return $objects;
    }

    /**
     * Parallel events query over multiple calendar URLs (curl_multi).
     * @param string[] $calendarUrls
     * @return array<string, CalendarObject[]> map url => objects
     */
    public function getEventsParallel(array $calendarUrls, \DateTimeInterface $start, \DateTimeInterface $end): array
    {
        if (empty($calendarUrls)) {
            return [];
        }
        $body = '<?xml version="1.0" encoding="utf-8" ?>
<C:calendar-query xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">
  <D:prop><D:getetag/><C:calendar-data/></D:prop>
  <C:filter><C:comp-filter name="VCALENDAR"><C:comp-filter name="VEVENT">
    <C:time-range start="' . $start->format('Ymd\THis\Z') . '"
                  end="' . $end->format('Ymd\THis\Z') . '"/>
  </C:comp-filter></C:comp-filter></C:filter>
</C:calendar-query>';

        $mh = curl_multi_init();
        $handles = [];
        foreach ($calendarUrls as $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => 'REPORT',
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/xml; charset=utf-8',
                    'Depth: 1',
                    $this->authHeaderValue(),
                ],
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $handles[$url] = $ch;
            curl_multi_add_handle($mh, $ch);
        }

        // run the transfers
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        $result = [];
        foreach ($handles as $url => $ch) {
            $response = curl_multi_getcontent($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if ($httpCode === 207 && $response) {
                $result[$url] = $this->parseQueryResponse($response, $url, $start, $end);
            } else {
                $result[$url] = [];
            }
        }
        curl_multi_close($mh);

        return $result;
    }

    /**
     * Get all tasks from a task list.
     *
     * @return CalendarObject[]
     */
    public function getTasks(string $taskListUrl, bool $includeCompleted = false): array
    {
        $filter = $includeCompleted
            ? '<C:comp-filter name="VTODO"/>'
            : '<C:comp-filter name="VTODO">
                <C:prop-filter name="COMPLETED">
                  <C:is-not-defined/>
                </C:prop-filter>
                <C:prop-filter name="STATUS">
                  <C:text-match negate-condition="yes">COMPLETED</C:text-match>
                </C:prop-filter>
              </C:comp-filter>';

        $body = '<?xml version="1.0" encoding="utf-8" ?>
<C:calendar-query xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">
  <D:prop>
    <D:getetag/>
    <C:calendar-data/>
  </D:prop>
  <C:filter>
    <C:comp-filter name="VCALENDAR">
      ' . $filter . '
    </C:comp-filter>
  </C:filter>
</C:calendar-query>';

        return $this->queryObjects($taskListUrl, $body, 'VTODO');
    }

    /**
     * Create or update a calendar object (event or task).
     */

    /**
     * Guard against SSRF and credential leakage (2026-12-03).
     *
     * Every object/collection URL that comes from the client is checked against
     * the configured base: same scheme, host and port, and a path inside the
     * base path. Otherwise sabre would fetch an arbitrary host -- and with
     * CURLAUTH_BASIC set above, it would hand the stored CalDAV password to it.
     */
    private function assertInsideBase(string $url): void
    {
        if ($url === '') {
            throw new \InvalidArgumentException('empty URL');
        }
        // Relative path: sabre resolves it against baseUri, which is fine.
        $c = parse_url($url);
        if ($c === false) {
            throw new \InvalidArgumentException('unparsable URL');
        }
        // Dot-Segmente wuerden die Pfadpruefung aushebeln (z.B. /test/../x),
        // obwohl der Host stimmt. Nach dem Decodieren ablehnen.
        $rawPath = rawurldecode($c['path'] ?? '/');
        foreach (explode('/', $rawPath) as $seg) {
            if ($seg === '..') {
                throw new \InvalidArgumentException('dot-segment in URL rejected');
            }
        }
        if (str_starts_with($url, '//')) {
            throw new \InvalidArgumentException('protocol-relative URL rejected');
        }
        if (empty($c['host']) && empty($c['scheme'])) {
            return;
        }
        $b = parse_url($this->baseUrl);
        if (!$b || empty($b['host']) || empty($c['host'])) {
            throw new \InvalidArgumentException('unparsable URL');
        }
        $norm = static function (array $u): string {
            $scheme = strtolower($u['scheme'] ?? 'http');
            $port = (int) ($u['port'] ?? ($scheme === 'https' ? 443 : 80));
            return $scheme . '://' . strtolower($u['host']) . ':' . $port;
        };
        if ($norm($b) !== $norm($c)) {
            throw new \InvalidArgumentException('URL outside the configured CalDAV base');
        }
        $bp = rtrim($b['path'] ?? '/', '/');
        $cp = $c['path'] ?? '/';
        if ($bp !== '' && $cp !== $bp && !str_starts_with($cp, $bp . '/')) {
            throw new \InvalidArgumentException('URL outside the configured CalDAV collection root');
        }
    }

    public function putObject(string $url, string $icalData, ?string $etag = null, bool $force = false): bool
    {
        try {
            $this->assertInsideBase($url);
        } catch (\InvalidArgumentException) {
            return false;
        }
        // Write access: on a stale ETag (412) retry once without If-Match
        // (e.g. when the browser still holds an old ETag after infinite scroll).
        $attempts = $force ? 1 : 2;
        for ($i = 0; $i < $attempts; $i++) {
            $headers = ['Content-Type' => 'text/calendar; charset=utf-8'];
            if ($i === 0 && $etag) {
                $headers['If-Match'] = '"' . trim($etag, '"') . '"';  // ETag gequotet (Radicale verlangt Quotes)
            } elseif ($i === 0 && !$force) {
                $headers['If-None-Match'] = '*';
            }
            // no header on the force retry
            $response = $this->client->request('PUT', $url, $icalData, $headers);
            if (in_array($response['statusCode'], [201, 204])) {
                return true;
            }
            // continue only on 412 (ETag conflict) and one more attempt
            if ($response['statusCode'] !== 412 || $i >= $attempts - 1) {
                break;
            }
        }
        return false;
    }

    /**
     * Fetch and parse a single calendar object (.ics).
     */
    public function getObject(string $url): ?\Sabre\VObject\Component\VCalendar
    {
        try {
            $this->assertInsideBase($url);
        } catch (\InvalidArgumentException) {
            return false;
        }
        $response = $this->client->request('GET', $url);
        if (!in_array($response['statusCode'], [200, 207]) || empty($response['body'])) {
            return null;
        }
        $vobj = \Sabre\VObject\Reader::read($response['body']);
        return $vobj instanceof \Sabre\VObject\Component\VCalendar ? $vobj : null;
    }

    /**
     * Delete a calendar object.
     */
    public function deleteObject(string $url, ?string $etag = null): bool
    {
        try {
            try {
            $this->assertInsideBase($url);
        } catch (\InvalidArgumentException) {
            return false;
        }
        } catch (\InvalidArgumentException) {
            return false;
        }
        $headers = [];
        if ($etag) {
            $headers['If-Match'] = '"' . trim($etag, '"') . '"';  // ETag gequotet (Radicale verlangt Quotes)
        }

        $response = $this->client->request('DELETE', $url, null, $headers);
        return in_array($response['statusCode'], [200, 204]);
    }

    /**
     * Create a new calendar or task list collection.
     */
    public function createCollection(string $url, string $displayName, string $type = 'VEVENT'): bool
    {
        try {
            $this->assertInsideBase($url);
        } catch (\InvalidArgumentException) {
            return false;
        }
        $component = $type === 'VTODO' ? 'VTODO' : 'VEVENT';
        $body = '<?xml version="1.0" encoding="utf-8" ?>
<C:mkcalendar xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">
  <D:set>
    <D:prop>
      <D:displayname>' . htmlspecialchars($displayName) . '</D:displayname>
      <C:supported-calendar-component-set>
        <C:comp name="' . $component . '"/>
      </C:supported-calendar-component-set>
    </D:prop>
  </D:set>
</C:mkcalendar>';

        $response = $this->client->request('MKCALENDAR', $url, $body, [
            'Content-Type' => 'application/xml; charset=utf-8',
        ]);
        return $response['statusCode'] === 201;
    }

    // --- Private helpers ---

    private function findCurrentUserPrincipal(string $url): ?string
    {
        try {
            $response = $this->client->propFind($url, [
                '{DAV:}current-user-principal',
            ], 0);
        } catch (\Throwable $e) {
            return null;
        }

        $principal = $response['{DAV:}current-user-principal'] ?? null;
        if (is_array($principal) && isset($principal[0]['value'])) {
            return $this->resolveUrl($url, $principal[0]['value']);
        }
        if (is_string($principal)) {
            return $this->resolveUrl($url, $principal);
        }

        return null;
    }

    private function findCalendarHome(string $principalUrl): ?string
    {
        try {
            $response = $this->client->propFind($principalUrl, [
                '{urn:ietf:params:xml:ns:caldav}calendar-home-set',
            ], 0);
        } catch (\Throwable $e) {
            return null;
        }

        $home = $response['{urn:ietf:params:xml:ns:caldav}calendar-home-set'] ?? null;
        if (is_array($home) && isset($home[0]['value'])) {
            return $this->resolveUrl($principalUrl, $home[0]['value']);
        }
        if (is_string($home)) {
            return $this->resolveUrl($principalUrl, $home);
        }

        return null;
    }

    /**
     * @return array<string, Collection>
     */
    private function propfindCollections(string $url): array
    {
        $props = [
            '{DAV:}resourcetype',
            '{DAV:}displayname',
            '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set',
            '{http://apple.com/ns/ical/}calendar-color',
            '{DAV:}current-user-privilege-set',
        ];

        try {
            $responses = $this->client->propFind($url, $props, 1);
        } catch (\Exception $e) {
            return [];
        }

        $collections = [];
        $pendingRefine = []; // [fullUrl => ['displayName','checks'=>[key=>[url,comp]]]]
        foreach ($responses as $href => $propSet) {
            if ($href === $url || $href === $url . '/') {
                continue; // Skip the parent
            }

            $resourceType = $propSet['{DAV:}resourcetype'] ?? null;
            if (!$resourceType) {
                continue;
            }

            $isCalendar = false;
            if ($resourceType instanceof \Sabre\DAV\Xml\Property\ResourceType) {
                $isCalendar = $resourceType->is('{urn:ietf:params:xml:ns:caldav}calendar');
            } elseif (is_array($resourceType)) {
                foreach ($resourceType as $type) {
                    if (is_array($type) && ($type['{urn:ietf:params:xml:ns:caldav}calendar'] ?? false)) {
                        $isCalendar = true;
                    }
                }
            }

            if (!$isCalendar) {
                continue;
            }

            $displayName = $propSet['{DAV:}displayname'] ?? basename(rtrim($href, '/'));
            $color = $propSet['{http://apple.com/ns/ical/}calendar-color'] ?? null;
            $components = $this->parseComponentSet(
                $propSet['{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set'] ?? null
            );

            $fullUrl = $this->resolveUrl($url, $href);

            // If the collection supports BOTH types (explicitly or by
            // default, because the server does not declare a
            // supported-calendar-component-set — e.g. Apple Reminders/Calendars on
            // Radicale), refine by content: VTODO lists should not appear as
            // calendars and calendars not as task lists. The checks are
            // collected and run in parallel AFTER the loop.
            if (in_array('VEVENT', $components, true) && in_array('VTODO', $components, true)) {
                $pendingRefine[$fullUrl] = [
                    'displayName' => is_string($displayName) ? $displayName : '',
                    'baseComponents' => $components,
                    'checks' => [
                        'VEVENT' . " " . $fullUrl => [$fullUrl, 'VEVENT'],
                        'VTODO' . " " . $fullUrl => [$fullUrl, 'VTODO'],
                    ],
                ];
                $collections[$fullUrl] = new Collection(
                    url: $fullUrl,
                    displayName: is_string($displayName) ? $displayName : basename(rtrim($href, '/')),
                    components: $components,
                    color: is_string($color) ? $color : null,
                );
                continue;
            }

            $collections[$fullUrl] = new Collection(
                url: $fullUrl,
                displayName: is_string($displayName) ? $displayName : basename(rtrim($href, '/')),
                components: $components,
                color: is_string($color) ? $color : null,
            );
        }

        // Run refinement checks (VEVENT/VTODO per ambiguous collection) in
        // parallel instead of sequentially (saves many ~1.4s REPORTs).
        if (!empty($pendingRefine)) {
            $allChecks = [];
            foreach ($pendingRefine as $fullUrl => $ref) {
                foreach ($ref['checks'] as $key => $check) {
                    $allChecks[$key] = $check;
                }
            }
            $result = $this->collectionHasComponentsParallel($allChecks);

            foreach ($pendingRefine as $fullUrl => $ref) {
                $detected = [];
                if (!empty($result['VEVENT' . "\0" . $fullUrl])) {
                    $detected[] = 'VEVENT';
                }
                if (!empty($result['VTODO' . "\0" . $fullUrl])) {
                    $detected[] = 'VTODO';
                }
                $components = $ref['baseComponents'];
                if (count($detected) === 1) {
                    $components = $detected;
                } elseif (count($detected) === 0) {
                    $components = $this->guessComponentsByName($ref['displayName']);
                }
                if (isset($collections[$fullUrl])) {
                    $collections[$fullUrl] = new Collection(
                        url: $fullUrl,
                        displayName: $collections[$fullUrl]->displayName,
                        components: $components,
                        color: $collections[$fullUrl]->color,
                    );
                }
            }
        }

        return $collections;
    }

    /**
     * @return string[]
     */
    /**
     * Checks multiple (url, comp) combinations in PARALLEL (curl_multi) for whether
     * the collection contains an object of the type. Returns [url|comp => bool].
     *
     * Radicale declares [VEVENT,VTODO,VJOURNAL] for every calendar, which would
     * otherwise run one REPORT per calendar x type sequentially (~1.4s).
     *
     * @param array<string, array{0: string, 1: string}> $checks
     * @return array<string, bool>
     */
    private function collectionHasComponentsParallel(array $checks): array
    {
        if (empty($checks)) {
            return [];
        }
        $mh = curl_multi_init();
        $handles = [];
        foreach ($checks as $key => [$url, $comp]) {
            $body = '<?xml version="1.0" encoding="utf-8" ?>
<C:calendar-query xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">
  <D:prop><D:getetag/></D:prop>
  <C:filter>
    <C:comp-filter name="VCALENDAR">
      <C:comp-filter name="' . $comp . '"/>
    </C:comp-filter>
  </C:filter>
</C:calendar-query>';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => 'REPORT',
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/xml; charset=utf-8',
                    'Depth: 1',
                    $this->authHeaderValue(),
                ],
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $handles[$key] = $ch;
            curl_multi_add_handle($mh, $ch);
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        $result = [];
        foreach ($handles as $key => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            // At least one <response> with a .ics object?
            $result[$key] = ($code === 207 && preg_match('#<[^>]*:?response[^>]*>.*?\.ics#is', $body ?? ''));
        }
        curl_multi_close($mh);
        return $result;
    }

    /**
     * Last resort for empty, ambiguous collections (no content, no
     * component-set declaration): guess the type from the display name.
     *
     * @return array<int, string>
     */
    private function guessComponentsByName(string $name): array
    {
        $n = mb_strtolower($name);
        foreach (['erinnerung', 'reminder', 'aufgabe', 'task', 'to-do', 'todo', 'tâche', 'tarea'] as $kw) {
            if (str_contains($n, $kw)) {
                return ['VTODO'];
            }
        }
        return ['VEVENT'];
    }

    /**
     * @return array<int, string>
     */
    private function parseComponentSet(mixed $componentSet): array
    {
        if ($componentSet === null) {
            return ['VEVENT', 'VTODO'];
        }

        if ($componentSet instanceof \Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet) {
            return $componentSet->getValue();
        }

        if (is_array($componentSet)) {
            $components = [];
            foreach ($componentSet as $comp) {
                if (is_array($comp)) {
                    // sabre/dav returns: [{name: '{...}comp', attributes: {name: 'VEVENT'}}]
                    if (isset($comp['attributes']['name'])) {
                        $components[] = $comp['attributes']['name'];
                    } elseif (isset($comp['name']) && !str_contains($comp['name'], '{')) {
                        $components[] = $comp['name'];
                    }
                } elseif (is_string($comp)) {
                    $components[] = $comp;
                }
            }
            return $components ?: ['VEVENT', 'VTODO'];
        }

        return ['VEVENT', 'VTODO'];
    }

    /**
     * @return CalendarObject[]
     */
    private function queryObjects(string $url, string $body, string $componentType): array
    {
        $response = $this->client->request('REPORT', $url, $body, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Depth' => '1',
        ]);

        if ($response['statusCode'] !== 207) {
            return [];
        }

        $objects = [];
        $parsed = $this->client->parseMultiStatus($response['body']);

        foreach ($parsed as $href => $propSet) {
            $calData = $propSet[200]['{urn:ietf:params:xml:ns:caldav}calendar-data'] ?? null;
            $etag = $propSet[200]['{DAV:}getetag'] ?? null;

            if (!$calData) {
                continue;
            }

            try {
                $vcalendar = VObject\Reader::read($calData);
                $component = $vcalendar->{$componentType} ?? null;
                if (!$component) {
                    continue;
                }

                $fullUrl = $this->resolveUrl($url, $href);
                $objects[] = new CalendarObject(
                    url: $fullUrl,
                    etag: is_string($etag) ? trim($etag, '"') : null,
                    component: $component,
                    vcalendar: $vcalendar,
                    rawData: $calData,
                );
            } catch (\Exception $e) {
                // Skip unparseable objects
                continue;
            }
        }

        return $objects;
    }

    private function resolveUrl(string $base, string $relative): string
    {
        if (str_starts_with($relative, 'http://') || str_starts_with($relative, 'https://')) {
            return $relative;
        }

        $parsed = parse_url($base);
        $scheme = $parsed['scheme'] ?? 'https';
        $host = $parsed['host'] ?? '';
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';

        if (str_starts_with($relative, '/')) {
            return "{$scheme}://{$host}{$port}{$relative}";
        }

        $basePath = rtrim($parsed['path'] ?? '/', '/');
        return "{$scheme}://{$host}{$port}{$basePath}/{$relative}";
    }
}
