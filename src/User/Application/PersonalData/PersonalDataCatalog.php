<?php

declare(strict_types=1);

namespace App\User\Application\PersonalData;

/**
 * What the platform stores about an account, by category, and what the account removal does with it (#1576, ADR 052).
 * The categories follow docs/04-features/user/personal-data-inventory.md. `PersonalDataCatalogTest` compares the lists
 * below with the database: a new column of `user` fails it until it is listed here (and in the inventory), and
 * PersonalDataReferenceCheck reports a foreign key to `user` that no reference lists (#2893). Plugins declare the
 * foreign keys of their own tables as person columns of their dataTables() (#2464, #2888); PersonalDataReferences
 * combines both.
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
        'pending_email' => 'account',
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

    /** Kind of record => its category, in display order (translation `personal_data.type.<kind>`). */
    public const array TYPES = [
        'password_resets' => 'sign_in',

        'responsible_hospitals' => 'access',
        'hospital_access' => 'access',
        'encounter_access' => 'access',
        'assignment_requests' => 'access',

        'terms' => 'consents',
        'cookie_consents' => 'consents',

        'notifications' => 'settings',
        'notification_settings' => 'settings',
        'table_settings' => 'settings',
        'saved_views' => 'settings',
        'favourites' => 'settings',
        'onboarding' => 'settings',
        'whats_new_items' => 'settings',
        'activity' => 'settings',
        'reactions' => 'settings',
        'help_votes' => 'settings',

        'imports' => 'contributions',
        'import_runs' => 'contributions',
        'posts' => 'contributions',
        'blog_comments' => 'contributions',
        'media' => 'contributions',
        'feedback' => 'contributions',
        'data_requests' => 'contributions',
        'data_request_comments' => 'contributions',
        'export_downloads' => 'contributions',
        'saved_view_changes' => 'contributions',
        'plugin_entries' => 'contributions',

        'hospital_changes' => 'decisions',
        'hospital_data_removals' => 'decisions',
        'access_grants_given' => 'decisions',
        'assignment_decisions' => 'decisions',
        'feedback_handling' => 'decisions',
        'board_decisions' => 'decisions',
        'encounter_decisions' => 'decisions',
        'indication_reviews' => 'decisions',
        'master_data' => 'decisions',
        'blog_settings' => 'decisions',
        'generation_runs' => 'decisions',

        'audit_entries' => 'audit',
    ];

    /**
     * Every foreign key to `user` in a table of the core as `table.column` => the kind of record it marks. Rows of one
     * table that refer to the account through several columns of the same kind count once.
     */
    public const array REFERENCES = [
        'reset_password_request.user_id' => 'password_resets',
        'hospital.owner_id' => 'responsible_hospitals',
        'hospital_access_grant.user_id' => 'hospital_access',
        'encounter_access_grant.user_id' => 'encounter_access',
        'hospital_assignment_request.requester_id' => 'assignment_requests',
        'terms_acceptance.user_id' => 'terms',
        'cookie_consent.user_id' => 'cookie_consents',
        'notification.recipient_id' => 'notifications',
        'notification_deduplication.recipient_id' => 'notifications',
        'notification_recipient_state.user_id' => 'notifications',
        'user_notification_preference.user_id' => 'notification_settings',
        'data_table_preference.user_id' => 'table_settings',
        'saved_explorer_view.created_by_id' => 'saved_views',
        'saved_explorer_view_favorite.user_id' => 'favourites',
        'user_onboarding_step.user_id' => 'onboarding',
        'user_whats_new_dismissal.user_id' => 'onboarding',
        'user_import_milestone.user_id' => 'onboarding',
        'user_whats_new_item_click.user_id' => 'whats_new_items',
        'user_activity.user_id' => 'activity',
        'reaction.user_id' => 'reactions',
        'help_feedback.user_id' => 'help_votes',
        'import.created_by_id' => 'imports',
        'import.updated_by_id' => 'imports',
        'import_run.initiated_by_id' => 'import_runs',
        'post.created_by_id' => 'posts',
        'post.updated_by_id' => 'posts',
        'post_comment.author_id' => 'blog_comments',
        'post_comment.created_by_id' => 'blog_comments',
        'post_comment.updated_by_id' => 'blog_comments',
        'media.created_by_id' => 'media',
        'media.updated_by_id' => 'media',
        'feedback.submitted_by_id' => 'feedback',
        'data_request.requester_id' => 'data_requests',
        'data_request_version.created_by_id' => 'data_requests',
        'data_request_comment.author_id' => 'data_request_comments',
        'data_request_export_download.user_id' => 'export_downloads',
        'saved_explorer_view.updated_by_id' => 'saved_view_changes',
        'hospital.created_by_id' => 'hospital_changes',
        'hospital.updated_by_id' => 'hospital_changes',
        'hospital_data_removal_run.requested_by_id' => 'hospital_data_removals',
        'hospital_access_grant.created_by_id' => 'access_grants_given',
        'hospital_access_grant.updated_by_id' => 'access_grants_given',
        'encounter_access_grant.created_by_id' => 'access_grants_given',
        'encounter_access_grant.updated_by_id' => 'access_grants_given',
        'hospital_assignment_request.decided_by_id' => 'assignment_decisions',
        'hospital_assignment_request.previous_owner_id' => 'assignment_decisions',
        'feedback.classified_by_id' => 'feedback_handling',
        'feedback.answered_by_id' => 'feedback_handling',
        'data_request_event.actor_id' => 'board_decisions',
        'data_request_vote.voter_id' => 'board_decisions',
        'data_request_round.opened_by_id' => 'board_decisions',
        'data_request_query_version.created_by_id' => 'board_decisions',
        'data_request_release.created_by_id' => 'board_decisions',
        'data_request_release.recipient_id' => 'board_decisions',
        'data_request_exclusion.member_id' => 'board_decisions',
        'data_request_exclusion.recorded_by_id' => 'board_decisions',
        'encounter.allocation_assigned_by_id' => 'encounter_decisions',
        'encounter_assignment_decision.decided_by_id' => 'encounter_decisions',
        'encounter_import.confirmed_by_id' => 'encounter_decisions',
        'encounter_pending_assignment.decided_by_id' => 'encounter_decisions',
        'indication_raw.reviewed_by_id' => 'indication_reviews',
        'indication_raw.first_matched_by_id' => 'indication_reviews',
        'assignment.created_by_id' => 'master_data',
        'assignment.updated_by_id' => 'master_data',
        'department.created_by_id' => 'master_data',
        'department.updated_by_id' => 'master_data',
        'dispatch_area.created_by_id' => 'master_data',
        'dispatch_area.updated_by_id' => 'master_data',
        'district.created_by_id' => 'master_data',
        'district.updated_by_id' => 'master_data',
        'indication_group.created_by_id' => 'master_data',
        'indication_group.updated_by_id' => 'master_data',
        'indication_normalized.created_by_id' => 'master_data',
        'indication_normalized.updated_by_id' => 'master_data',
        'indication_raw.created_by_id' => 'master_data',
        'indication_raw.updated_by_id' => 'master_data',
        'infection.created_by_id' => 'master_data',
        'infection.updated_by_id' => 'master_data',
        'occasion.created_by_id' => 'master_data',
        'occasion.updated_by_id' => 'master_data',
        'secondary_transport.created_by_id' => 'master_data',
        'secondary_transport.updated_by_id' => 'master_data',
        'speciality.created_by_id' => 'master_data',
        'speciality.updated_by_id' => 'master_data',
        'state.created_by_id' => 'master_data',
        'state.updated_by_id' => 'master_data',
        'post_category.created_by_id' => 'blog_settings',
        'post_category.updated_by_id' => 'blog_settings',
        'post_tag.created_by_id' => 'blog_settings',
        'post_tag.updated_by_id' => 'blog_settings',
        'generation_run.initiated_by_id' => 'generation_runs',
        'audit_log.actor_id' => 'audit_entries',
    ];
}
