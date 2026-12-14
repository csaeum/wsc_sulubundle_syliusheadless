<?php

/*
 * This file is part of WSC_SuluBundle_SyliusHeadless.
 *
 * (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
 *
 * This source file is subject to the GNU Affero General Public License v3
 * that is bundled with this source code in the file LICENSE.
 */

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

// Wird von der Regel header_comment in jede PHP-Datei geschrieben und geprüft.
// Damit setzt die CI die Lizenzvorgabe durch, statt sich auf Handarbeit zu verlassen.
$header = <<<'EOF'
    This file is part of WSC_SuluBundle_SyliusHeadless.

    (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu

    This source file is subject to the GNU Affero General Public License v3
    that is bundled with this source code in the file LICENSE.
    EOF;

$finder = (new Finder())
    ->in([__DIR__ . '/src', __DIR__ . '/tests'])
    ->append([__FILE__]);

return (new Config())
    // Nötig für declare_strict_types: der Fixer gilt als risky, weil strikte Typen
    // das Laufzeitverhalten ändern können.
    ->setRiskyAllowed(true)
    ->setRules([
        '@PSR12' => true,
        'header_comment' => [
            'header' => $header,
            'comment_type' => 'comment',
            'location' => 'after_open',
            'separate' => 'both',
        ],
        'declare_strict_types' => true,
        'ordered_imports' => ['sort_algorithm' => 'alpha'],
        'no_unused_imports' => true,
        'trailing_comma_in_multiline' => ['elements' => ['arrays', 'arguments', 'parameters']],
        'single_quote' => true,
        'array_syntax' => ['syntax' => 'short'],
    ])
    ->setFinder($finder);
