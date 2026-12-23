import { tracked } from '@glimmer/tracking';
import PkComponent from '../utils/pk-component';

/** Names the list as it stands now and keeps it as a tab. */
export default class PkSaveViewComponent extends PkComponent {
    @tracked draft = { name: '', shared: false, count: true };

    get list() {
        return this.args.args.list;
    }

    get company() {
        return this.currentUser.company?.name ?? this.currentUser.getCompany?.()?.name;
    }

    get summary() {
        return this.intl.t('pallet.ui.kit.columns-and-sort', {
            count: this.list.shownColumns.length,
            sort: this.list.columns.find((column) => column.sort === this.list.sort.replace('-', ''))?.label ?? this.intl.t('common.created-at'),
        });
    }

    share = (shared) => this.put('draft', 'shared', shared);

    save = async (event) => {
        event.preventDefault();
        const view = await this.act('save', () => this.list.writeView({ ...this.draft, name: this.draft.name.trim(), filters: this.args.args.filters }));
        if (view) {
            this.args.close(view);
        }
    };
}
