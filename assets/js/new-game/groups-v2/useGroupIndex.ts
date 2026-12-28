/** The drawer's list of groups: the active ones and the archive, searched, a page at a time. */
import { useNotifications } from '@/composables/useNotifications';
import type { SessionGroupSummary } from '@/design-system';
import { getCurrentScope, onScopeDispose, shallowRef, watch } from 'vue';
import type { GroupStore } from './useGroupStore';

type State = 'active' | 'archived';

/** The pause after typing in the search. */
const SEARCH_MS = 250;

export function useGroupIndex(store: GroupStore) {
    const search = shallowRef('');
    const archive = shallowRef(false);
    const lists = {
        active: { groups: shallowRef<SessionGroupSummary[] | null>(null), more: shallowRef(false), pages: 1, reads: 0 },
        archived: { groups: shallowRef<SessionGroupSummary[] | null>(null), more: shallowRef(false), pages: 1, reads: 0 },
    };

    /** The pages shown so far, read again together: a change in one moves groups between them. */
    async function read(state: State): Promise<void> {
        const list = lists[state];
        const number = ++list.reads;
        const text = search.value.trim();
        try {
            const groups: SessionGroupSummary[] = [];
            let more = false;
            for (let page = 0; page < list.pages; page++) {
                const answer = await store.api.list(state, text, page);
                groups.push(...answer.groups);
                more = answer.more;
                if (!more) break;
            }
            if (number !== list.reads) return;
            list.groups.value = groups;
            list.more.value = more;
        } catch (error) {
            if (number === list.reads) useNotifications().notifyError(error);
        }
    }

    /** Whether the list is on screen: hidden, a change only waits for the next showing. */
    let shown = false;
    function refresh(): void {
        if (!shown) return;
        void read('active');
        // A search looks into the closed archive too: what it finds there opens it.
        if (archive.value || search.value.trim()) void read('archived');
    }

    function show(visible: boolean): void {
        shown = visible;
        refresh();
    }

    function more(state: State): void {
        lists[state].pages++;
        void read(state);
    }

    let timer: ReturnType<typeof setTimeout> | undefined;
    watch(search, () => {
        clearTimeout(timer);
        lists.active.pages = lists.archived.pages = 1;
        timer = setTimeout(refresh, SEARCH_MS);
    });
    watch(archive, (open) => open && void read('archived'));
    store.onChange(refresh);
    if (getCurrentScope()) onScopeDispose(() => clearTimeout(timer));

    return {
        search,
        archive,
        groups: lists.active.groups,
        more: lists.active.more,
        archived: lists.archived.groups,
        moreArchived: lists.archived.more,
        show,
        loadMore: more,
    };
}
