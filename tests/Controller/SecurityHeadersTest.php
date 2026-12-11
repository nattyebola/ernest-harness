<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Conversation;
use App\Entity\User;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The site's security headers (config/packages/nelmio_security.yaml) as a browser gets them.
 * Workspace files keep their own CSP: ConversationFilesTest.
 */
final class SecurityHeadersTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAnHtmlPageCarriesEverySecurityHeaderOnce(): void
    {
        $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        $headers = $this->client->getResponse()->headers;
        $sent = [];
        foreach (['X-Frame-Options', 'X-Content-Type-Options', 'Referrer-Policy', 'Permissions-Policy', 'Cross-Origin-Opener-Policy'] as $name) {
            $sent[$name] = $headers->all(strtolower($name));
        }
        self::assertSame(
            [
                'X-Frame-Options' => ['DENY'],
                'X-Content-Type-Options' => ['nosniff'],
                'Referrer-Policy' => ['strict-origin-when-cross-origin'],
                'Permissions-Policy' => ['microphone=(self), camera=(), geolocation=(), payment=(), usb=()'],
                'Cross-Origin-Opener-Policy' => ['same-origin'],
            ],
            $sent,
        );
        self::assertCount(1, $headers->all('content-security-policy'));
        self::assertFalse($headers->has('Content-Security-Policy-Report-Only'), 'Enforced, not only reported.');
        self::assertFalse($headers->has('Strict-Transport-Security'), 'No HSTS while the site is served over http.');
        self::assertFalse($headers->has('X-Content-Security-Policy'), "Internet Explorer's header is not sent.");
    }

    public function testScriptsAreBlockedUnlessTheyCarryThePagesNonce(): void
    {
        $crawler = $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        $policy = (string) $this->client->getResponse()->headers->get('Content-Security-Policy');
        self::assertSame(1, preg_match("/script-src 'strict-dynamic' 'report-sample' 'nonce-([^']+)'/", $policy, $match), $policy);
        $nonce = $match[1];
        foreach (["default-src 'self'", "style-src 'self' 'unsafe-inline'", "img-src 'self' data:", "media-src 'self' blob:", "object-src 'none'", "base-uri 'none'", "frame-ancestors 'none'", "form-action 'self'", 'report-uri /csp-report'] as $directive) {
            self::assertStringContainsString($directive, $policy);
        }
        // font-src and connect-src are 'self' through default-src: nelmio leaves out a directive that repeats it.
        self::assertStringNotContainsString("'unsafe-inline' 'nonce-", $policy, 'No CSP level 1 fallback for scripts.');

        // Every script of the page carries it: the inline script of the default theme (it follows the system's light or
        // dark mode), the import map and its entry point; Turbo reads it too.
        $scripts = $crawler->filter('script');
        self::assertGreaterThanOrEqual(2, $scripts->count());
        self::assertSame(array_fill(0, $scripts->count(), $nonce), $scripts->extract(['nonce']));
        self::assertSame($nonce, $crawler->filter('meta[name="csp-nonce"]')->attr('content'));
        // No polyfill (import maps are Widely available): no script from another origin.
        self::assertStringNotContainsString('es-module-shims', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('jsdelivr', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/login');
        self::assertStringNotContainsString($nonce, (string) $this->client->getResponse()->headers->get('Content-Security-Policy'), 'A new nonce for every response.');
    }

    public function testAnErrorPageCarriesThemToo(): void
    {
        $this->client->request('GET', '/nothing-here-at-all');

        self::assertResponseStatusCodeSame(404);
        $headers = $this->client->getResponse()->headers;
        self::assertSame('DENY', $headers->get('X-Frame-Options'));
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        // No CSP here: in debug (dev, test), Symfony's ErrorListener removes it from an error page so that its own
        // exception page works; never in prod.
        self::assertFalse($headers->has('Content-Security-Policy'));
    }

    public function testALiveComponentRequestStillWorksAndCarriesThem(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = new Conversation(Uuid::v7(), $owner, 'Volcans', self::ollama());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();
        $this->client->loginUser($owner);
        $title = $this->createLiveComponent('ConversationTitle', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client);

        $title->call('edit');

        self::assertResponseIsSuccessful();
        // The full policy, without a nonce: a Live response renders no <script>, so it allows none.
        self::assertMatchesRegularExpression("/^default-src 'self'; .*script-src 'strict-dynamic' 'report-sample';/", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertCount(1, $title->render()->crawler()->filter('input[name="conversation_title[title]"]'));
    }

    public function testAViolationReportIsAcceptedWithoutAnAccount(): void
    {
        $this->client->request('POST', '/csp-report', server: ['CONTENT_TYPE' => 'application/csp-report'], content: (string) json_encode(['csp-report' => [
            'document-uri' => 'http://localhost/login',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'inline',
            'script-sample' => 'alert(1)',
            'disposition' => 'report',
        ]]));

        self::assertResponseStatusCodeSame(204);
    }

    public function testAMalformedReportIsRefused(): void
    {
        $this->client->request('POST', '/csp-report', content: '{"not": "a report"}');

        self::assertResponseStatusCodeSame(400);
    }

    public function testOneClientCannotFloodTheReports(): void
    {
        // One kernel for every request: the limiter's test storage lives as long as it (rate_limiter.yaml).
        $this->client->disableReboot();
        $report = (string) json_encode(['csp-report' => ['effective-directive' => 'img-src', 'blocked-uri' => 'http://localhost/x.png']]);
        for ($i = 0; $i < 30; ++$i) {
            $this->client->request('POST', '/csp-report', content: $report);
            self::assertResponseStatusCodeSame(204);
        }

        $this->client->request('POST', '/csp-report', content: $report);

        self::assertResponseStatusCodeSame(429);
    }

    public function testLoggingOutClearsTheBrowsersCacheAndStorageButNotItsCookies(): void
    {
        $this->client->loginUser($this->user('marie@example.com'));
        $crawler = $this->client->request('GET', '/profile');
        $token = $crawler->filter('form[action="/logout"] input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/logout', ['_csrf_token' => $token]);

        self::assertResponseRedirects('/login');
        self::assertSame('"cache", "storage"', $this->client->getResponse()->headers->get('Clear-Site-Data'));
    }

    public function testLoggingOutDropsTheMercureSubscriberCookie(): void
    {
        $this->client->loginUser($this->user('marie@example.com'));
        $crawler = $this->client->request('GET', '/profile');
        $token = $crawler->filter('form[action="/logout"] input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/logout', ['_csrf_token' => $token]);

        $mercure = array_values(array_filter(
            $this->client->getResponse()->headers->getCookies(),
            static fn (Cookie $cookie): bool => str_contains(strtolower($cookie->getName()), 'mercure'),
        ));
        self::assertCount(1, $mercure);
        self::assertTrue($mercure[0]->isCleared(), 'The subscriber cookie is sent back expired.');
    }

    public function testTheLogoutFormLeavesTurboForARealNavigation(): void
    {
        $this->client->loginUser($this->user('marie@example.com'));
        $crawler = $this->client->request('GET', '/profile');

        // A real navigation empties Turbo's in-memory page cache: Back after logout cannot show the previous account.
        self::assertSame('false', $crawler->filter('form[action="/logout"]')->attr('data-turbo'));
    }

    private function user(string $email): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setLocale('en');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);

        return $user;
    }
}
