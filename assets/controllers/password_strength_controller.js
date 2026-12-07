import { Controller } from '@hotwired/stimulus';

import { evaluatePassword } from '../lib/password-strength.js';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['input', 'feedback', 'meter', 'meterBar', 'meterLabel', 'requirement'];

    static values = {
        policy: Object,
        strengthLabels: Array,
        acceptableLabel: String,
    };

    connect() {
        this.evaluate();
    }

    evaluate() {
        const evaluation = evaluatePassword(this.inputTarget.value, this.policyValue);

        this.updateMeter(evaluation);
        this.updateRequirements(evaluation.checks);
    }

    updateMeter({ strength, percent, label, barClass }) {
        const labels = this.strengthLabelsValue;

        this.meterTarget.setAttribute('aria-valuenow', String(percent));
        this.meterBarTarget.style.width = `${percent}%`;
        this.meterBarTarget.classList.remove('bg-danger', 'bg-warning', 'bg-success');
        this.meterBarTarget.classList.add(barClass);
        this.feedbackTarget.classList.toggle('opacity-75', 'none' === label);

        if ('none' === label) {
            this.meterLabelTarget.textContent = '';
        } else if ('acceptable' === label) {
            this.meterLabelTarget.textContent = this.acceptableLabelValue;
        } else {
            this.meterLabelTarget.textContent = labels[strength] ?? labels[0] ?? '';
        }
    }

    updateRequirements(checks) {
        this.requirementTargets.forEach((element) => {
            const key = element.dataset.passwordStrengthRequirementParam;
            const met = checks[key] ?? false;
            const metIcon = element.querySelector(
                '[data-password-strength-target="requirementMetIcon"]',
            );
            const openIcon = element.querySelector(
                '[data-password-strength-target="requirementOpenIcon"]',
            );

            element.classList.toggle('text-success', met);
            element.classList.toggle('text-secondary', !met);

            if (metIcon) {
                metIcon.classList.toggle('d-none', !met);
            }

            if (openIcon) {
                openIcon.classList.toggle('d-none', met);
            }
        });
    }
}
