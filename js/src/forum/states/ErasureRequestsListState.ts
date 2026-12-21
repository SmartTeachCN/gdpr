import app from 'flarum/forum/app';
import type ErasureRequest from '../../common/models/ErasureRequest';

export default class ErasureRequestsListState {
  loading: boolean = false;
  requestsLoaded: boolean = false;

  forReview() {
    // The store also contains the current user's request, even when it isn't in the moderation queue.
    return app.store.all<ErasureRequest>('user-erasure-requests').filter((request) => request.status() === 'user_confirmed');
  }

  load() {
    if (this.requestsLoaded) {
      return;
    }

    this.loading = true;
    m.redraw();

    app.store
      .find('user-erasure-requests')
      .then(
        () => (this.requestsLoaded = true),
        () => {}
      )
      .then(() => {
        this.loading = false;
        m.redraw();
      });
  }
}
