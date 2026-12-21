import type ErasureRequest from '../../common/models/ErasureRequest';
export default class ErasureRequestsListState {
    loading: boolean;
    requestsLoaded: boolean;
    forReview(): ErasureRequest[];
    load(): void;
}
