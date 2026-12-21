import app from 'flarum/forum/app';
import ErasureRequestsListState from './states/ErasureRequestsListState';
import ExportAvailableNotification from './components/ExportAvailableNotification';
import extendUserSettingsPage from './extenders/extendUserSettingsPage';
import extendHeaderSecondary from './extenders/extendHeaderSecondary';
import extendUserControls from './extenders/extendUserControls';
import addAnonymousBadges from './extenders/addAnonymousBadges';

export { default as extend } from './extend';

app.initializers.add('flarum-gdpr', () => {
  app.erasureRequests = new ErasureRequestsListState();

  app.notificationComponents.gdprExportAvailable = ExportAvailableNotification;

  extendUserSettingsPage();
  extendHeaderSecondary();
  extendUserControls();
  addAnonymousBadges();

  if (app.data.gdprErasureCancelled === true) {
    app.alerts.show({ type: 'success' }, app.translator.trans('flarum-gdpr.forum.erasure_request_cancelled'));
  } else if (app.data.gdprErasureSubmitted === true) {
    app.alerts.show({ type: 'success' }, app.translator.trans('flarum-gdpr.forum.erasure_request_submitted'));
  }
});

// Expose compat API
import gdprCompat from './compat';
import { compat } from '@flarum/core/forum';

Object.assign(compat, gdprCompat);
