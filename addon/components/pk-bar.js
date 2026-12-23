import Component from '@glimmer/component';
import { htmlSafe } from '@ember/template';

/** A level bar. `@value` is a percentage, `@tone` a tone class (`pk-warn`). */
export default class PkBarComponent extends Component {
    get style() {
        return htmlSafe(`width: ${Math.min(100, Math.max(0, Number(this.args.value) || 0))}%`);
    }
}
