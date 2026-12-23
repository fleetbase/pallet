import PkComponent, { tracked } from '../../utils/pk-component';

/** Shows one person what is expected at one location. Their name and reason stay with the count. */
export default class CycleCountRevealComponent extends PkComponent {
    @tracked reason = '';

    reveal = async (event) => {
        event.preventDefault();
        const { id, place } = this.args.args;
        const screen = await this.act('reveal', () => this.api.post(`counts/${id}/reveal`, { location: place.uuid, reason: this.reason }));
        if (screen) {
            this.args.close(screen);
        }
    };
}
