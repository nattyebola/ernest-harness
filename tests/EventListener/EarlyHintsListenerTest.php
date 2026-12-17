<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Entity\User;
use App\EventListener\EarlyHintsListener;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\WebLink\Link;

/**
 * The 103 itself cannot be seen here (PHP's CLI sends no informational response): what it announces must be what the
 * page then links, or the browser fetches each file twice.
 */
final class EarlyHintsListenerTest extends WebTestCase
{
    public function testAVisitorGetsBothDefaultThemesEachForItsColorScheme(): void
    {
        $client = self::createClient();

        $links = $this->hrefs(self::getContainer()->get(EarlyHintsListener::class)->links(), 'preload');

        $client->request('GET', '/login', server: ['HTTP_SEC_FETCH_DEST' => 'document']);
        self::assertResponseIsSuccessful();
        $page = $client->getCrawler();
        foreach (['(prefers-color-scheme: light)', '(prefers-color-scheme: dark)'] as $media) {
            $href = (string) $page->filter(\sprintf('link[rel="stylesheet"][media="%s"]', $media))->attr('href');
            self::assertSame($media, $links[$href] ?? null, $href.' is announced for its color scheme');
        }
    }

    public function testAnAccountGetsItsOwnTheme(): void
    {
        self::bootKernel();
        $user = new User();
        $user->setEmail('early-hints@example.test');
        $user->setTheme('cyborg');
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $links = $this->hrefs(self::getContainer()->get(EarlyHintsListener::class)->links(), 'preload');

        $cyborg = self::getContainer()->get(Packages::class)->getUrl('vendor/bootswatch/dist/cyborg/bootstrap.min.css');
        self::assertSame('all', $links[$cyborg] ?? null);
        self::assertCount(0, array_filter(array_keys($links), static fn (string $href): bool => str_contains($href, '/flatly/') || str_contains($href, '/darkly/')));
    }

    /**
     * A module announced before the import map loads its imports without it (404), and Firefox refuses the map.
     */
    public function testEveryStylesheetThePageLinksIsAnnouncedAndNoModule(): void
    {
        $client = self::createClient();
        $client->request('GET', '/login', server: ['HTTP_SEC_FETCH_DEST' => 'document']);
        $page = $client->getCrawler();

        $links = self::getContainer()->get(EarlyHintsListener::class)->links();

        foreach ($links as $link) {
            self::assertSame(['preload'], array_values($link->getRels()), $link->getHref());
            self::assertSame('style', $link->getAttributes()['as'] ?? null, $link->getHref());
        }
        $linked = $page->filter('link[rel="stylesheet"]')->each(static fn ($link): string => (string) $link->attr('href'));
        self::assertNotEmpty($linked);
        $announced = array_keys($this->hrefs($links, 'preload'));
        sort($linked);
        sort($announced);
        self::assertSame($linked, $announced);
    }

    /**
     * @param list<Link> $links
     *
     * @return array<string, string|null> href => media, for the links of one relation
     */
    private function hrefs(array $links, string $rel): array
    {
        $hrefs = [];
        foreach ($links as $link) {
            if (\in_array($rel, $link->getRels(), true)) {
                $media = $link->getAttributes()['media'] ?? null;
                $hrefs[$link->getHref()] = \is_string($media) ? $media : null;
            }
        }

        return $hrefs;
    }
}
