/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*!
 * [KIMAI] KimaiDatePicker: single date selects (currently unused)
 */

import { Litepicker } from 'litepicker';
import 'litepicker/dist/plugins/mobilefriendly';
import { DateTime } from 'luxon';
import KimaiFormPlugin from "./KimaiFormPlugin";

export default class KimaiDatePicker extends KimaiFormPlugin {

    constructor(selector)
    {
        super();
        this._selector = selector;
    }

    init()
    {
        window.disableLitepickerStyles = true;
        this._pickers = [];
    }

    /**
     * @param {HTMLFormElement} form
     * @return boolean
     */
    supportsForm(form) // eslint-disable-line no-unused-vars
    {
        return true;
    }

    /**
     * @param {HTMLFormElement} form
     */
    activateForm(form)
    {
        const FIRST_DOW = this.getConfigurations().getFirstDayOfWeek(false);
        const LANGUAGE = this.getConfigurations().getLanguage();

        let options = {
            buttonText: {
                previousMonth: `<i class="fas fa-chevron-left"></i>`,
                nextMonth: `<i class="fas fa-chevron-right"></i>`,
                apply: this.translate('confirm'),
                cancel: this.translate('cancel'),
            },
        };

        const newPickers = [].slice.call(form.querySelectorAll(this._selector)).map((element) => {
            if (element.dataset.format === undefined) {
                console.log('Trying to bind litepicker to an element without data-format attribute');
            }
            if (element.hasAttribute('min') !== undefined) {
                options = {...options, ...{
                    'minDate': element.getAttribute('min'),
                }};
            }
            if (element.hasAttribute('max') !== undefined) {
                options = {...options, ...{
                    'maxDate': element.getAttribute('max'),
                }};
            }
            options = {...options, ...{
                format: element.dataset.format,
                showTooltip: false,
                element: element,
                lang: LANGUAGE,
                autoRefresh: true,
                firstDay: FIRST_DOW, // Litepicker: 0 = Sunday, 1 = Monday
                setup: (picker) => {
                    const popup = picker.ui;
                    const syncInput = () => this.syncInput(picker, element);
                    let focusListeners, inPopup = false;
                    const stopWatching = () => {
                        focusListeners?.abort();
                        inPopup = false;
                    };
                    picker.on('before:show', syncInput);
                    picker.on('show', () => {
                        focusListeners = new AbortController();
                        const {signal} = focusListeners;
                        popup.addEventListener('pointerdown', () => { inPopup = true; }, {capture: true, signal});
                        document.addEventListener('pointerup', () => { inPopup = false; }, {capture: true, signal});
                        document.addEventListener('pointercancel', () => { inPopup = false; }, {capture: true, signal});
                        document.addEventListener('focusin', (event) => {
                            // Bootstrap can redirect focus before the calendar receives the click.
                            if (!inPopup && event.target !== element && !popup.contains(event.target)) {
                                picker.hide();
                            }
                        }, {signal});
                    });
                    picker.on('hide', stopWatching);
                    picker.on('destroy', stopWatching);

                    // Litepicker also calls hide() from its document click handler, before a form can submit.
                    const hide = picker.hide.bind(picker);
                    picker.hide = () => {
                        syncInput();
                        const value = element.value;
                        hide();
                        element.value = value;
                    };

                    // nasty hack, because litepicker does not trigger change event on the input and the available
                    // event "selected" is triggered way to often, even when moving the cursor inside the input
                    // element (not even typing is necessary) and so we have to make sure that the manual "click" event
                    // (works for touch as well) happened before we actually dispatch the change event manually ...
                    // what? report forms would be submitted upon cursor move without the "preselect” check
                    picker.on('preselect', (date1, date2) => {  // eslint-disable-line no-unused-vars
                        picker._wasPreselected = true;
                    });
                    picker.on('selected', (date1, date2) => {  // eslint-disable-line no-unused-vars
                        if (picker._wasPreselected !== undefined) {
                            element.dispatchEvent(new Event('change', {bubbles: true}));
                            delete picker._wasPreselected;
                        }
                    });

                    // only if mobile.friendly plugin is activated
                    if (picker.backdrop !== undefined) {
                        // the node needs to be moved, so the flat form layout works properly (e.g. for date types)
                        document.body.appendChild(picker.backdrop);
                    }
                },
            }};

            return [element, new Litepicker(this.prepareOptions(options))];
        });

        this._pickers = this._pickers.concat(newPickers);
    }

    syncInput(picker, element)
    {
        const {format, lang, singleMode, delimiter} = picker.options;
        const selected = [picker.getStartDate(), picker.getEndDate()].filter(Boolean);
        const value = element.value;
        if (value === selected.map((d) => d.format(format, lang)).join(delimiter)) {
            return;
        }

        // Accept unpadded dates, but reject impossible dates rather than rolling them into the next month.
        const inputFormat = format.replace('YYYY', 'yyyy').replace(/D{1,2}/, 'd').replace(/M{1,2}/, 'M');
        const dates = (singleMode ? [value] : value.split(delimiter)).map((part) =>
            DateTime.fromFormat(part.trim(), inputFormat, {locale: lang, numberingSystem: 'latn', zone: 'local'})
        );

        if (dates.length !== (singleMode ? 1 : 2) || dates.some((d) => !d.isValid)) {
            if (selected.length > 0) {
                picker.clearSelection();
                element.value = value;
            }
            return;
        }

        picker.setStartDate(dates[0].toJSDate());
        if (!singleMode) {
            picker.setEndDate(dates[1].toJSDate());
        }
        picker.gotoDate(picker.getStartDate());
        element.value = value;
    }

    prepareOptions(options)
    {
        return {...options, ...{
            plugins: ['mobilefriendly'],
        }};
    }

    /**
     * @param {HTMLFormElement} form
     */
    destroyForm(form)
    {
        [].slice.call(form.querySelectorAll(this._selector)).map((element) => {
            for (let i = 0; i < this._pickers.length; i++) {
                if (this._pickers[i][0] === element) {
                    this._pickers[i][1].destroy();
                    this._pickers.splice(i, 1);
                }
            }
        });
    }

}
