<?php

declare(strict_types=1);

return [
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class => ['all' => true],
    Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle::class => ['all' => true],
    Symfony\Bundle\DebugBundle\DebugBundle::class => ['dev' => true],
    Symfony\Bundle\TwigBundle\TwigBundle::class => ['all' => true],
    Symfony\Bundle\WebProfilerBundle\WebProfilerBundle::class => ['dev' => true, 'test' => true],
    Symfony\UX\StimulusBundle\StimulusBundle::class => ['all' => true],
    Symfony\UX\Turbo\TurboBundle::class => ['all' => true],
    Twig\Extra\TwigExtraBundle\TwigExtraBundle::class => ['all' => true],
    Symfony\Bundle\SecurityBundle\SecurityBundle::class => ['all' => true],
    Symfony\Bundle\MonologBundle\MonologBundle::class => ['all' => true],
    Symfony\Bundle\MakerBundle\MakerBundle::class => ['dev' => true],
    Doctrine\Bundle\FixturesBundle\DoctrineFixturesBundle::class => ['dev' => true, 'test' => true, 'demo' => true],
    Symfony\UX\TwigComponent\TwigComponentBundle::class => ['all' => true],
    Zenstruck\Foundry\ZenstruckFoundryBundle::class => ['dev' => true, 'test' => true, 'demo' => true],
    Symfony\UX\Icons\UXIconsBundle::class => ['all' => true],
    EasyCorp\Bundle\EasyAdminBundle\EasyAdminBundle::class => ['all' => true],
    SymfonyCasts\Bundle\ResetPassword\SymfonyCastsResetPasswordBundle::class => ['all' => true],
    SymfonyCasts\Bundle\VerifyEmail\SymfonyCastsVerifyEmailBundle::class => ['all' => true],
    Symfony\UX\LiveComponent\LiveComponentBundle::class => ['all' => true],
    Sentry\SentryBundle\SentryBundle::class => ['all' => true],
    DAMA\DoctrineTestBundle\DAMADoctrineTestBundle::class => ['test' => true],
    Nelmio\SecurityBundle\NelmioSecurityBundle::class => ['all' => true],
    Symfony\UX\Pagination\UXPaginationBundle::class => ['all' => true],
    Symfony\UX\Inspector\UXInspectorBundle::class => ['dev' => true],
    // Test-only encounter schema plugin `inpatient_stay` (ADR 037, #1274).
    App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayTestBundle::class => ['test' => true],
    App\Tests\Fixtures\Plugin\MinimalPlugin\MinimalPluginTestBundle::class => ['test' => true],
    App\Tests\Fixtures\Plugin\HospitalNotes\HospitalNotesTestBundle::class => ['test' => true],
    // Encounter schema plugin `ed_visit`: ED visits with MTS (ADR 037, #1300), Composer path package in plugins/ed-visit.
    Cois\Plugin\EdVisit\EdVisitBundle::class => ['all' => true],
    // Second factor with an authenticator app (#1357, ADR 040).
    Scheb\TwoFactorBundle\SchebTwoFactorBundle::class => ['all' => true],
];
