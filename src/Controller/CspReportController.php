<?php

declare(strict_types=1);

namespace App\Controller;

use Nelmio\SecurityBundle\Controller\ContentSecurityPolicyController;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where browsers send the violations of the site's CSP (report-uri, config/packages/nelmio_security.yaml): nelmio's
 * controller filters the noise (extensions, old browsers) and logs the rest in the "csp" channel. Public (the login
 * page has the policy too), so one client sends a few reports a minute at most: a page that breaks the policy reports
 * each violation once, a script that would flood the log is cut off.
 */
final class CspReportController extends AbstractController
{
    #[Route('/csp-report', name: 'app_csp_report', methods: ['POST'])]
    // Per client (its IP, or its IPv6 /64): an empty 429 rather than an error page, which would also be logged
    #[RateLimit('csp_reports')]
    public function __invoke(
        Request $request,
        #[Autowire(service: 'nelmio_security.csp_reporter_controller')]
        ContentSecurityPolicyController $reports,
        ?RateLimitExceededException $rateLimited = null,
    ): Response {
        if ($rateLimited instanceof RateLimitExceededException) {
            return new Response(null, Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $reports->indexAction($request);
    }
}
