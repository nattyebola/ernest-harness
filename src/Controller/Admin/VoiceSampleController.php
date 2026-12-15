<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Sharing\LimitReached;
use App\Voice\VoiceSamples;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;

/**
 * The voice sample an <audio> element of the section "Voice" plays (VoiceConnectorList, button "Listen"): a short
 * sentence read by the model, provider and voice chosen in the form, before they are saved. A paid call the first
 * time only (VoiceSamples keeps it).
 *
 * A GET without CSRF token, admins only. A cross-site <audio> does not carry the session cookie (SameSite=Lax), but a
 * top-level navigation does, and this URL holds nothing secret: another site could make an admin's browser pay for
 * samples. So a request the browser marks as coming from another site (Sec-Fetch-Site) is refused; the page's own
 * <audio> is "same-origin". So is an image or a link the model puts in an answer (a diagram's `img:` node): only what
 * the browser asks for an <audio> (Sec-Fetch-Dest) is served.
 */
#[IsGranted('ROLE_ADMIN')]
final class VoiceSampleController extends AbstractController
{
    #[Route('/admin/voice/sample', name: 'admin_voice_sample', methods: ['GET'])]
    // A sample a day in the admin's browser (a 404 too: a voice the provider does not have).
    #[Cache(maxage: 86400, public: false)]
    public function __invoke(
        Request $request,
        VoiceSamples $samples,
        LoggerInterface $logger,
        #[MapQueryParameter] string $model = '',
        #[MapQueryParameter] string $provider = '',
        #[MapQueryParameter] string $voice = '',
    ): Response {
        // Absent (an older browser, a test client): allowed, the admin rule still applies.
        if (\in_array($request->headers->get('Sec-Fetch-Site'), ['cross-site', 'same-site'], true)
            || 'audio' !== $request->headers->get('Sec-Fetch-Dest', 'audio')) {
            throw $this->createAccessDeniedException();
        }
        try {
            $path = $samples->path($model, $provider, $voice);
        } catch (\InvalidArgumentException) {
            throw $this->createNotFoundException();
        } catch (LimitReached) {
            return new Response('', Response::HTTP_TOO_MANY_REQUESTS);
        } catch (PlatformException|HttpException $e) {
            $logger->warning('Voice sample not synthesized ({model}, {voice}): {error}', ['model' => $model, 'voice' => $voice, 'error' => $e->getMessage()]);

            return new Response('', Response::HTTP_BAD_GATEWAY);
        }

        return new BinaryFileResponse($path, headers: ['Content-Type' => 'audio/mpeg']);
    }
}
