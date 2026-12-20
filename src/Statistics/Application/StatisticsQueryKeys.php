<?php

declare(strict_types=1);

namespace App\Statistics\Application;

final class StatisticsQueryKeys
{
    public const string SCOPE = 'scope';
    public const string HOSPITAL = 'hospital';
    public const string COHORT = 'cohort';
    public const string STATE = 'state';
    public const string DISPATCH_AREA = 'dispatch_area';
    public const string PERIOD = 'period';
    public const string YEAR = 'year';
    public const string MONTH = 'month';
    public const string QUARTER = 'quarter';

    public const string ANALYSIS = 'analysis';
    public const string VIEW = 'view';
    public const string CHART = 'chart';
    public const string DIMENSION = 'dimension';
    public const string CHART_MEASURE = 'chart_measure';

    public const string COMPARISON_SCOPE = 'comparison_scope';
    public const string COMPARISON_COHORT = 'comparison_cohort';
    public const string COMPARISON_STATE = 'comparison_state';
    public const string COMPARISON_DISPATCH_AREA = 'comparison_dispatch_area';
    public const string COMPARISON_PERIOD = 'comparison_period';
    public const string COMPARISON_YEAR = 'comparison_year';
    public const string COMPARISON_MONTH = 'comparison_month';
    public const string COMPARISON_QUARTER = 'comparison_quarter';
    public const string COMPARISON_HOSPITAL = 'comparison_hospital';

    /** @var list<string> */
    public const array REMOVE_COMPARISON_SCOPE_DEPENDENT = [
        self::COMPARISON_HOSPITAL,
        self::COMPARISON_COHORT,
        self::COMPARISON_STATE,
        self::COMPARISON_DISPATCH_AREA,
    ];

    /** @var list<string> */
    public const array REMOVE_COMPARISON_PERIOD_DEPENDENT = [
        self::COMPARISON_YEAR,
        self::COMPARISON_MONTH,
        self::COMPARISON_QUARTER,
    ];

    /** @var list<string> */
    public const array REMOVE_COMPARISON_MONTH_DEPENDENT = [
        self::COMPARISON_MONTH,
    ];

    /** @var list<string> */
    public const array REMOVE_COMPARISON_QUARTER_DEPENDENT = [
        self::COMPARISON_QUARTER,
        self::COMPARISON_MONTH,
    ];

    public const string GEO_SEGMENT = 'geo_segment';
    public const string GEO_PROFILE = 'geo_profile';

    public const string REPORT = 'report';
    public const string LIMIT = 'limit';
    public const string PER_PAGE = 'per_page';
    public const string PAGE = 'page';
    public const string COMPARE = 'compare';

    /** @var list<string> */
    public const array PRIMARY_FILTERS = [
        self::SCOPE,
        self::HOSPITAL,
        self::COHORT,
        self::STATE,
        self::DISPATCH_AREA,
        self::PERIOD,
        self::YEAR,
        self::MONTH,
        self::QUARTER,
    ];

    /** @var list<string> */
    public const array COMPARISON_FILTERS = [
        self::COMPARISON_SCOPE,
        self::COMPARISON_HOSPITAL,
        self::COMPARISON_COHORT,
        self::COMPARISON_STATE,
        self::COMPARISON_DISPATCH_AREA,
        self::COMPARISON_PERIOD,
        self::COMPARISON_YEAR,
        self::COMPARISON_MONTH,
        self::COMPARISON_QUARTER,
    ];

    /** @var list<string> */
    public const array REMOVE_COMPARISON_MODE = [
        self::COMPARE,
        self::PAGE,
        ...self::COMPARISON_FILTERS,
    ];

    public const string INDICATION_A = 'indication_a';
    public const string INDICATION_B = 'indication_b';
    public const string SUBJECT_A_TYPE = 'subject_a_type';
    public const string SUBJECT_A_ID = 'subject_a_id';
    public const string SUBJECT_A_DIMENSION = 'subject_a_dimension';
    public const string SUBJECT_B_TYPE = 'subject_b_type';
    public const string SUBJECT_B_ID = 'subject_b_id';
    public const string SUBJECT_B_DIMENSION = 'subject_b_dimension';

    /** @var list<string> */
    public const array INSIGHT_COMPARE_SUBJECT_KEYS = [
        self::INDICATION_A,
        self::INDICATION_B,
        self::SUBJECT_A_TYPE,
        self::SUBJECT_A_ID,
        self::SUBJECT_A_DIMENSION,
        self::SUBJECT_B_TYPE,
        self::SUBJECT_B_ID,
        self::SUBJECT_B_DIMENSION,
    ];

    /** @var list<string> */
    public const array REMOVE_SCOPE_DEPENDENT = [
        self::HOSPITAL,
        self::COHORT,
        self::STATE,
        self::DISPATCH_AREA,
        self::PAGE,
        self::GEO_SEGMENT,
        self::GEO_PROFILE,
    ];

    /** @var list<string> */
    public const array REMOVE_PERIOD_DEPENDENT = [
        self::YEAR,
        self::MONTH,
        self::QUARTER,
        self::PAGE,
    ];

    /** @var list<string> */
    public const array REMOVE_MONTH_DEPENDENT = [
        self::MONTH,
    ];

    /** @var list<string> */
    public const array REMOVE_QUARTER_DEPENDENT = [
        self::QUARTER,
        self::MONTH,
    ];

    /** @var list<string> */
    public const array DRAWER_FILTERS = [
        'gender',
        'urgency',
        'age_group',
        'department',
        'speciality',
        'requiresResus',
        'requiresCathlab',
        'isVentilated',
        'isShock',
        'isCPR',
        'isPregnant',
        'isWorkAccident',
        'isInfectious',
        'infection',
        'departmentWasClosed',
    ];

    /**
     * Drawer filters with three states: all cases, yes, no (#2822).
     *
     * @var list<string>
     */
    public const array DRAWER_FLAGS = [
        'requiresResus',
        'requiresCathlab',
        'isVentilated',
        'isShock',
        'isCPR',
        'isPregnant',
        'isWorkAccident',
        'isInfectious',
        'departmentWasClosed',
    ];
}
