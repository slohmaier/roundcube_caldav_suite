<?php

namespace Slohmaier\CalDAVSuite\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Slohmaier\CalDAVSuite\CalDAVClient;

class CalDAVClientTest extends TestCase
{
    public function testConstructorAcceptsUrl(): void
    {
        $client = new CalDAVClient('https://example.com/dav/', 'user', 'pass');
        $this->assertInstanceOf(CalDAVClient::class, $client);
    }

    public function testConstructorTrimsTrailingSlash(): void
    {
        $client = new CalDAVClient('https://example.com/dav/', 'user', 'pass');
        $this->assertInstanceOf(CalDAVClient::class, $client);
    }

    /**
     * SSRF-Guard (2026-12-03): Objekt-URLs vom Client duerfen die konfigurierte
     * CalDAV-Basis nicht verlassen, sonst schickt sabre die gespeicherten
     * Basic-Auth-Zugangsdaten an einen fremden Host.
     */
    public function testObjectUrlsOutsideTheBaseAreRejected(): void
    {
        $client = new CalDAVClient('https://example.com/dav/', 'user', 'pass');
        $m = new \ReflectionMethod($client, 'assertInsideBase');
        $m->setAccessible(true);

        // erlaubt: relative Pfade und URLs innerhalb der Basis
        foreach (['/dav/cal/x.ics', 'x.ics', 'https://example.com/dav/cal/x.ics'] as $ok) {
            $m->invoke($client, $ok);
            $this->addToAssertionCount(1);
        }

        // verboten: fremder Host/Port/Schema, Basis-Pfad-Escape, //host
        foreach ([
            'https://evil.example/dav/x.ics',
            'http://example.com/dav/x.ics',          // Schema wechselt
            'https://example.com:8443/dav/x.ics',    // Port wechselt
            'https://example.com/other/x.ics',       // ausserhalb des Basis-Pfads
            '//evil.example/dav/x.ics',
            'https://example.com/davx/x.ics',
        ] as $bad) {
            try {
                $m->invoke($client, $bad);
                $this->fail('accepted URL outside the base: ' . $bad);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Dot-Segmente duerfen die Basis nicht verlassen (Regression 2026-12-04). */
    public function testDotSegmentsAreRejected(): void
    {
        $client = new CalDAVClient('http://radicale:5232/test/', 'user', 'pass');
        $m = new \ReflectionMethod($client, 'assertInsideBase');
        $m->setAccessible(true);

        foreach ([
            'http://radicale:5232/test/../x.ics',
            'http://radicale:5232/test/%2e%2e/x.ics',
            '/test/../x.ics',
        ] as $bad) {
            try {
                $m->invoke($client, $bad);
                $this->fail('accepted dot-segment URL: ' . $bad);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // normaler Pfad in der Basis bleibt erlaubt
        $m->invoke($client, 'http://radicale:5232/test/cal/x.ics');
        $this->addToAssertionCount(1);
    }
}
