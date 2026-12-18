import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';

/**
 * Pallet's settings, for all of their pages (see `routes/settings/*` and `PkSettings`). The console's
 * unsaved-changes bar finds `saveSettings` and `discardSettings` here and the page that is drawn answers them.
 */
export default class PalletSettingsController extends Controller {
    /** Which page is open: the last part of its route. */
    @tracked page = 'general';
    /** What the server answered: settings, defaults, which are used, and whether this person may change them. */
    @tracked body = null;
    /** The settings as typed, saved or not. */
    @tracked draft = null;
    /** The `PkSettings` that is drawn. */
    screen = null;

    saveSettings() {
        return this.screen?.save();
    }

    discardSettings() {
        return this.screen?.discard();
    }
}
