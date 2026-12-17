<?php

/*
 * This file is part of the Secret Santa project.
 *
 * (c) JoliCode <coucou@jolicode.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JoliCode\SecretSanta\Controller;

use JoliCode\SecretSanta\Application\WebexApplication;
use JoliCode\SecretSanta\Exception\AuthenticationException;
use JoliCode\SecretSanta\Model\ApplicationToken;
use JoliCode\SecretSanta\Webex\MessageSender;
use JoliCode\SecretSanta\Webex\UserExtractor;
use JoliCode\SecretSanta\Webex\WebexProvider;
use League\OAuth2\Client\Token\AccessToken;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;

class WebexController extends AbstractController
{
    public function __construct(
        private string $webexClientId,
        private string $webexClientSecret,
        private string $webexWebhookSecret,
        private RouterInterface $router,
    ) {
    }

    /**
     * Ask for Webex authentication and store the AccessToken in Session.
     */
    #[Route('/auth/webex', name: 'webex_authenticate', methods: ['GET'])]
    public function authenticate(Request $request, WebexApplication $webexApplication, UserExtractor $userExtractor): Response
    {
        $session = $request->getSession();

        $provider = new WebexProvider([
            'clientId' => $this->webexClientId,
            'clientSecret' => $this->webexClientSecret,
            'redirectUri' => $this->router->generate('webex_authenticate', [], RouterInterface::ABSOLUTE_URL),
            'timeout' => 10,
        ]);

        if ($request->query->has('error')) {
            if ('invalid_scope' === $request->query->get('error')) {
                throw new AuthenticationException(WebexApplication::APPLICATION_CODE, 'Webex refused to grant the permissions we need.');
            }

            return $this->redirectToRoute('homepage');
        }

        if (!$request->query->has('code')) {
            // Coming from the homepage: a new Secret Santa starts from scratch, whatever the previous one left in session
            $webexApplication->reset();

            // If we don't have an authorization code then get one
            $options = [
                'scope' => [
                    'spark:kms', // This scope is required to give your integration permission to interact with encrypted content (such as messages).
                    'spark:memberships_read',
                    'spark:rooms_read',
                    'spark:people_read',
                ],
            ];
            $authUrl = $provider->getAuthorizationUrl($options);

            $session->set(WebexApplication::SESSION_KEY_STATE, $provider->getState());

            return new RedirectResponse($authUrl);
        }

        // Check given state against previously stored one to mitigate CSRF attack, it can only be used once
        $expectedState = $session->remove(WebexApplication::SESSION_KEY_STATE);

        if (!$request->query->get('state') || $request->query->get('state') !== $expectedState) {
            throw new AuthenticationException(WebexApplication::APPLICATION_CODE, 'Your sign-in session has expired, or the link was opened in another browser.');
        }

        try {
            // Try to get an access token (using the authorization code grant)
            /** @var AccessToken $token */
            $token = $provider->getAccessToken('authorization_code', [
                'code' => $request->query->get('code'),
            ]);

            $appToken = new ApplicationToken($token->getToken());
        } catch (\Exception $e) {
            throw new AuthenticationException(WebexApplication::APPLICATION_CODE, 'Webex did not answer properly when we asked for your account.', $e);
        }

        $admin = $userExtractor->getMe($token->getToken());
        $webexApplication->setToken($appToken);
        $webexApplication->setAdmin($admin);

        return new RedirectResponse($this->router->generate('run', [
            'application' => $webexApplication->getCode(),
        ]));
    }

    #[Route('/landing/webex', name: 'webex_landing', methods: ['GET'])]
    public function landing(): Response
    {
        return $this->render('webex/landing.html.twig');
    }

    #[Route('/bot/webex', name: 'webex_bot', methods: ['POST'])]
    public function bot(Request $request, MessageSender $messageSender): Response
    {
        // Webex signs each webhook call with the secret given at the webhook creation
        // https://developer.webex.com/docs/api/guides/webhooks#handling-requests-from-webex
        $signature = (string) $request->headers->get('X-Spark-Signature');
        $expectedSignature = hash_hmac('sha1', $request->getContent(), $this->webexWebhookSecret);

        if ('' === $this->webexWebhookSecret || !hash_equals($expectedSignature, $signature)) {
            return new Response('Invalid signature.', Response::HTTP_FORBIDDEN);
        }

        try {
            $eventData = $request->toArray();
        } catch (JsonException) {
            return new Response('Invalid payload.', Response::HTTP_BAD_REQUEST);
        }

        if ('messages' !== ($eventData['resource'] ?? null)) {
            return new Response();
        }

        if ('created' !== ($eventData['event'] ?? null)) {
            return new Response();
        }

        // Avoid to answer to ourselves
        if ('secret-santa@webex.bot' === ($eventData['data']['personEmail'] ?? null)) {
            return new Response();
        }

        $personId = $eventData['data']['personId'] ?? null;

        if (!\is_string($personId) || '' === $personId) {
            return new Response('Invalid payload.', Response::HTTP_BAD_REQUEST);
        }

        $messageSender->sendDummyBotAnswer($personId);

        return new Response();
    }
}
