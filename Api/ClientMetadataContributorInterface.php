<?php
/**
 * Copyright © Two.inc All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Two\Gateway\Api;

/**
 * Adds fields to the X-Two-Client-Metadata header the API adapter sends on
 * every call to Two (ABN-649). A module that changes the storefront, such as
 * the Hyvä Checkout extension, registers one in its di.xml under the
 * `contributors` argument of Two\Gateway\Service\Api\ClientMetadata.
 *
 * Implementing the interface is optional: a module that must also install
 * next to a core release without it provides a public getClientMetadata()
 * method alone, and is called the same way.
 *
 * A contributor cannot replace the fields the core plugin sets (plugin,
 * platform and runtime). Any value that breaks the header's rule (1 to 64
 * printable ASCII characters, no space at either end) is left out, and a
 * contributor that throws adds nothing, so a contributor can never fail a call.
 */
interface ClientMetadataContributorInterface
{
    /**
     * @return array<string, string|null> header field name => value; null or
     *         an empty string leaves the field out
     */
    public function getClientMetadata(): array;
}
