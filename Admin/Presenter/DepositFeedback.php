<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace CatalogAssistant\Admin\Presenter;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\Exception\TokenAuthenticationException;
use Thelia\Tools\TokenProvider;

/**
 * What the deposit, series and feature screens share: the token of the writes, the message shown after one, the page of
 * a record that does not exist.
 */
final readonly class DepositFeedback
{
    public const DOMAIN = 'catalogassistant.bo.default-twig';

    public function __construct(
        private TokenProvider $tokens,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * Only the token of the body counts: one in the address is ignored.
     */
    public function tokenIsValid(Request $request): bool
    {
        try {
            return $this->tokens->checkToken((string) $request->request->get('_token', ''));
        } catch (TokenAuthenticationException) {
            return false;
        }
    }

    /**
     * @param array<string, scalar> $routeParameters
     * @param array<string, scalar> $messageParameters
     */
    public function back(Request $request, string $route, array $routeParameters, string $message, array $messageParameters = [], string $type = 'error'): RedirectResponse
    {
        $this->flash($request, $type, $message, $messageParameters);

        return new RedirectResponse($this->urls->generate($route, $routeParameters));
    }

    /**
     * @param array<string, scalar> $parameters
     */
    public function flash(Request $request, string $type, string $message, array $parameters = [], string $domain = self::DOMAIN): void
    {
        $session = $request->hasSession() ? $request->getSession() : null;

        if ($session instanceof FlashBagAwareSessionInterface) {
            $text = $this->translator->trans($message, $parameters, $domain);

            // A form sent twice (a double click, a slow answer) writes twice before the first redirect is read: the
            // same sentence is shown once.
            if (!\in_array($text, $session->getFlashBag()->peek($type), true)) {
                $session->getFlashBag()->add($type, $text);
            }
        }
    }

    /**
     * The reason an exception of the module gives: its English sentence is a key of the catalog, kept as it is when the
     * catalog does not know it.
     *
     * @param array<string, scalar> $parameters
     */
    public function reason(string $message, array $parameters = [], string $domain = self::DOMAIN): string
    {
        return $this->translator->trans($message, $parameters, $domain);
    }

    public function notFound(): Response
    {
        return new Response('Not found', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
