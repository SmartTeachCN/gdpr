import app from 'flarum/forum/app';
import Modal from 'flarum/common/components/Modal';
import Button from 'flarum/common/components/Button';
import extractText from 'flarum/common/utils/extractText';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import Mithril from 'mithril';
import type User from 'flarum/common/models/User';
import type ErasureRequest from '../../common/models/ErasureRequest';

export default class RequestErasureModal extends Modal {
  reason!: Stream<string>;
  password!: Stream<string>;
  private passwordRequired = app.forum.attribute<boolean>('erasurePasswordRequired');
  user!: User | null;

  oninit(vnode: Mithril.Vnode) {
    super.oninit(vnode);

    this.reason = Stream('');
    this.password = Stream('');

    this.user = app.session.user;
  }

  className() {
    return 'RequestErasureModal Modal--small';
  }

  title() {
    return app.translator.trans('flarum-gdpr.forum.request_erasure.title');
  }

  content() {
    return (
      <div className="Modal-body">
        <div className="Form Form--centered">{this.fields().toArray()}</div>
      </div>
    );
  }

  fields() {
    const items = new ItemList<Mithril.Children>();

    const currRequest = this.user?.erasureRequest();

    if (currRequest && currRequest.status() !== 'cancelled') {
      items.add(
        'status',
        <div className="Form-group">
          <p className="helpText">{app.translator.trans(`flarum-gdpr.forum.request_erasure.status.${currRequest.status()}`)}</p>
        </div>
      );

      if (currRequest.reason()) {
        items.add(
          'reason',
          <div className="Form-group">
            <p className="helpText">{app.translator.trans('flarum-gdpr.forum.request_erasure.reason', { reason: currRequest.reason() })}</p>
          </div>
        );
      }

      if (currRequest.status() === 'user_confirmed') {
        items.add(
          'cancel',
          <div className="Form-group">
            <Button className="Button Button--primary Button--block" onclick={this.oncancel.bind(this)} loading={this.loading}>
              {app.translator.trans('flarum-gdpr.forum.request_erasure.cancel_button')}
            </Button>
          </div>
        );
      }
    } else {
      items.add('text', <p className="helpText">{app.translator.trans('flarum-gdpr.forum.request_erasure.text')}</p>);
      items.add('coolingOff', <p className="helpText">{app.translator.trans('flarum-gdpr.forum.request_erasure.cooling_off')}</p>);

      if (this.passwordRequired) {
        items.add(
          'password',
          <div className="Form-group">
            <input
              type="password"
              name="password"
              autocomplete="current-password"
              required
              disabled={this.loading}
              className="FormControl"
              bidi={this.password}
              placeholder={extractText(app.translator.trans('flarum-gdpr.forum.request_erasure.password_label'))}
            />
          </div>
        );
      }

      items.add(
        'reason',
        <div className="Form-group">
          <textarea
            name="reason"
            disabled={this.loading}
            className="FormControl"
            value={this.reason()}
            oninput={(e: Event) => {
              const target = e.target as HTMLTextAreaElement | null;
              if (target) {
                this.reason(target.value);
              }
            }}
            placeholder={extractText(app.translator.trans('flarum-gdpr.forum.request_erasure.reason_label'))}
          ></textarea>
        </div>
      );

      items.add(
        'submit',
        <div className="Form-group">
          {Button.component(
            {
              className: 'Button Button--primary Button--block',
              type: 'submit',
              loading: this.loading,
              disabled: this.loading,
            },
            app.translator.trans('flarum-gdpr.forum.request_erasure.request_button')
          )}
        </div>
      );
    }

    return items;
  }

  oncancel() {
    const request = this.user?.erasureRequest();
    if (!request || request.status() !== 'user_confirmed' || this.loading) return;

    this.loading = true;
    this.alertAttrs = null;

    const done = this.loaded.bind(this);
    request.delete({}, { errorHandler: this.onerror.bind(this) }).then(done, done);
  }

  data() {
    return { reason: this.reason() };
  }

  onsubmit(e: Event) {
    e.preventDefault();
    if (this.loading) return;

    this.loading = true;
    this.alertAttrs = null;

    app.store
      .createRecord<ErasureRequest>('user-erasure-requests')
      .save(this.data(), {
        meta: this.passwordRequired ? { password: this.password() } : undefined,
        errorHandler: this.onerror.bind(this),
      })
      .then(() => window.location.replace(app.forum.attribute('baseUrl')), this.loaded.bind(this));
  }
}
