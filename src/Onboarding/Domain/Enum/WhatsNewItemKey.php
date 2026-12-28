<?php

declare(strict_types=1);

namespace App\Onboarding\Domain\Enum;

/**
 * Items of the "What's new for you" card (#1485). A release lists its items in `WhatsNewService::RELEASES`.
 */
enum WhatsNewItemKey: string
{
    case DisplayName = 'display_name';
    case MyHospitals = 'my_hospitals';
    case AllocationExport = 'allocation_export';
    case HelpGlossary = 'help_glossary';
    case TwoFactor = 'two_factor';
    case SettingsOverview = 'settings_overview';
    case SubmissionRhythm = 'submission_rhythm';
    case PersonalData = 'personal_data';
    case AllocationList = 'allocation_list';
    case OverviewClosures = 'overview_closures';
    case ExplorerMonths = 'explorer_months';
}
