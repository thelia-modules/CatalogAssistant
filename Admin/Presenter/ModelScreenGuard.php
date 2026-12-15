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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\Exception\TokenAuthenticationException;
use Thelia\Tools\TokenProvider;

/**
 * What the screens of a supplier model share: the token of the writes, and the messages shown after them.
 */
final readonly class ModelScreenGuard
{
    public const DOMAIN = 'catalogassistant.bo.default-twig';

    public function __construct(
        private TokenProvider $tokens,
        private TranslatorInterface $translator,
    ) {
    }

    public function tokenIsValid(Request $request): bool
    {
        try {
            return $this->tokens->checkToken((string) $request->request->get('_token', ''));
        } catch (TokenAuthenticationException) {
            return false;
        }
    }

    /**
     * @param array<string, string|int> $parameters
     */
    public function flash(Request $request, string $type, string $message, array $parameters = []): void
    {
        $session = $request->hasSession() ? $request->getSession() : null;

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $this->translator->trans($message, $parameters, self::DOMAIN));
        }
    }
}
