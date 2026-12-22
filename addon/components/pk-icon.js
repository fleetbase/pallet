import Component from '@glimmer/component';
import PK_ICONS from '../utils/pk-icons';

/** One of the kit's line icons. `@size` is its width and height in px (13). */
export default class PkIconComponent extends Component {
    get path() {
        return PK_ICONS[this.args.name] ?? PK_ICONS.box;
    }

    get size() {
        return this.args.size ?? 13;
    }
}
