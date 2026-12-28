import './bootstrap.js';
import { installPrintPreparation } from './lib/print-preparation.js';
import { startSentryBrowser } from './lib/sentry-browser.js';

import './styles/app.css';
import './styles/domain-colours.css';
import './styles/pages/content-blocks.css';
import './styles/pages/page-navigation.css';
import './styles/pages/analytics-library.css';

import '@tabler/core/dist/css/tabler.min.css';
import '@tabler/core';

import './styles/footer.css';
import './styles/navigation.css';
import './styles/main-content.css';
import './styles/page-header.css';
import './styles/feedback-widget.css';
import './styles/charts.css';
import './styles/reactions.css';
import './styles/print.css';

installPrintPreparation(window, document);

// Browser error and performance measurement (#974): loads the SDK only when the page carries its settings.
startSentryBrowser(window, document, () => import('@sentry/browser'));
