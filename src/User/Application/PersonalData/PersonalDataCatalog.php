<?php

declare(strict_types=1);

namespace App\User\Application\PersonalData;

/**
 * What the platform stores about an account, by category, and what the account removal does with it (#1576, ADR 052).
 * The categories follow docs/04-features/user/personal-data-inventory.md. `PersonalDataCatalogTest` compares the lists
 * below with the database: a new column of `user` or a new foreign key to `user` fails it until it is listed here (and
 * in the inventory).
 */
final class PersonalDataCatalog
{
    /** Category => what the account removal does with it, in display order. */
    public const array CATEGORIES = [
        'account' => PersonalDataTreatment::Replaced,
        'sign_in' => PersonalDataTreatment::Removed,
        'access' => PersonalDataTreatment::Removed,
        'consents' => PersonalDataTreatment::Removed,
        'settings' => PersonalDataTreatment::Removed,
        'contributions' => PersonalDataTreatment::Kept,
        'decisions' => PersonalDataTreatment::Kept,
        'audit' => PersonalDataTreatment::Kept,
    ];

    /** Every column of `user` => its category. */
    public const array ACCOUNT_COLUMNS = [
        'id' => 'account',
        'username' => 'account',
        'email' => 'account',
        'display_name' => 'account',
        'locale' => 'account',
        'is_verified' => 'account',
        'is_enabled' => 'account',
        'created_at' => 'account',
        'updated_at' => 'account',
        'deleted_at' => 'account',
        'password' => 'sign_in',
        'credentials_expired' => 'sign_in',
        'login_link_enabled' => 'sign_in',
        'totp_secret_encrypted' => 'sign_in',
        'totp_enabled_at' => 'sign_in',
        'backup_code_hashes' => 'sign_in',
        'login_locked_until' => 'sign_in',
        'roles' => 'access',
        'receives_monthly_submission_reminder' => 'settings',
    ];

    /** Every foreign key to `user` as `table.column` => its category. */
    public const array REFERENCES = [
        'reset_password_request.user_id' => 'sign_in',

        'hospital.owner_id' => 'access',
        'hospital_access_grant.user_id' => 'access',
        'encounter_access_grant.user_id' => 'access',
        'hospital_assignment_request.requester_id' => 'access',

        'terms_acceptance.user_id' => 'consents',
        'cookie_consent.user_id' => 'consents',

        'notification.recipient_id' => 'settings',
        'notification_deduplication.recipient_id' => 'settings',
        'notification_recipient_state.user_id' => 'settings',
        'user_notification_preference.user_id' => 'settings',
        'data_table_preference.user_id' => 'settings',
        'user_onboarding_step.user_id' => 'settings',
        'user_whats_new_dismissal.user_id' => 'settings',
        'user_import_milestone.user_id' => 'settings',
        'user_activity.user_id' => 'settings',
        'saved_explorer_view.created_by_id' => 'settings',
        'saved_explorer_view_favorite.user_id' => 'settings',
        'reaction.user_id' => 'settings',
        'help_feedback.user_id' => 'settings',

        'import.created_by_id' => 'contributions',
        'import.updated_by_id' => 'contributions',
        'import_run.initiated_by_id' => 'contributions',
        'post.created_by_id' => 'contributions',
        'post.updated_by_id' => 'contributions',
        'post_comment.author_id' => 'contributions',
        'post_comment.created_by_id' => 'contributions',
        'post_comment.updated_by_id' => 'contributions',
        'media.created_by_id' => 'contributions',
        'media.updated_by_id' => 'contributions',
        'feedback.submitted_by_id' => 'contributions',
        'data_request.requester_id' => 'contributions',
        'data_request_version.created_by_id' => 'contributions',
        'data_request_comment.author_id' => 'contributions',
        'data_request_export_download.user_id' => 'contributions',
        'saved_explorer_view.updated_by_id' => 'contributions',

        'hospital.created_by_id' => 'decisions',
        'hospital.updated_by_id' => 'decisions',
        'hospital_access_grant.created_by_id' => 'decisions',
        'hospital_access_grant.updated_by_id' => 'decisions',
        'encounter_access_grant.created_by_id' => 'decisions',
        'encounter_access_grant.updated_by_id' => 'decisions',
        'hospital_assignment_request.decided_by_id' => 'decisions',
        'hospital_assignment_request.previous_owner_id' => 'decisions',
        'feedback.classified_by_id' => 'decisions',
        'feedback.answered_by_id' => 'decisions',
        'data_request_event.actor_id' => 'decisions',
        'data_request_vote.voter_id' => 'decisions',
        'data_request_round.opened_by_id' => 'decisions',
        'data_request_query_version.created_by_id' => 'decisions',
        'data_request_release.created_by_id' => 'decisions',
        'data_request_release.recipient_id' => 'decisions',
        'data_request_exclusion.member_id' => 'decisions',
        'data_request_exclusion.recorded_by_id' => 'decisions',
        'encounter.allocation_assigned_by_id' => 'decisions',
        'encounter_assignment_decision.decided_by_id' => 'decisions',
        'encounter_import.confirmed_by_id' => 'decisions',
        'encounter_match.decided_by_id' => 'decisions',
        'encounter_match_carry_over_item.decided_by_id' => 'decisions',
        'encounter_match_carry_over_validation_item.decided_by_id' => 'decisions',
        'encounter_pending_assignment.decided_by_id' => 'decisions',
        'encounter_validation_item.decided_by_id' => 'decisions',
        'encounter_validation_sample.created_by_id' => 'decisions',
        'indication_raw.reviewed_by_id' => 'decisions',
        'indication_raw.first_matched_by_id' => 'decisions',
        'generation_run.initiated_by_id' => 'decisions',
        'post_category.created_by_id' => 'decisions',
        'post_category.updated_by_id' => 'decisions',
        'post_tag.created_by_id' => 'decisions',
        'post_tag.updated_by_id' => 'decisions',
        'assignment.created_by_id' => 'decisions',
        'assignment.updated_by_id' => 'decisions',
        'department.created_by_id' => 'decisions',
        'department.updated_by_id' => 'decisions',
        'dispatch_area.created_by_id' => 'decisions',
        'dispatch_area.updated_by_id' => 'decisions',
        'district.created_by_id' => 'decisions',
        'district.updated_by_id' => 'decisions',
        'indication_group.created_by_id' => 'decisions',
        'indication_group.updated_by_id' => 'decisions',
        'indication_normalized.created_by_id' => 'decisions',
        'indication_normalized.updated_by_id' => 'decisions',
        'indication_raw.created_by_id' => 'decisions',
        'indication_raw.updated_by_id' => 'decisions',
        'infection.created_by_id' => 'decisions',
        'infection.updated_by_id' => 'decisions',
        'occasion.created_by_id' => 'decisions',
        'occasion.updated_by_id' => 'decisions',
        'secondary_transport.created_by_id' => 'decisions',
        'secondary_transport.updated_by_id' => 'decisions',
        'speciality.created_by_id' => 'decisions',
        'speciality.updated_by_id' => 'decisions',
        'state.created_by_id' => 'decisions',
        'state.updated_by_id' => 'decisions',

        'audit_log.actor_id' => 'audit',
    ];
}
