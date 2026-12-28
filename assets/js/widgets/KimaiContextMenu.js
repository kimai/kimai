/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*!
 * [KIMAI] KimaiContextMenu: help to create, position and display context menus
 */

export default class KimaiContextMenu {

    /**
     * @param {string} id
     */
    constructor(id)
    {
        this.id = id;
    }

    /**
     * @returns {HTMLElement}
     */
    getContextMenuElement()
    {
        if (document.getElementById(this.id) === null) {
            const temp = document.createElement('div');
            temp.id = this.id;
            temp.classList.add('dropdown-menu', 'd-none');
            document.body.appendChild(temp);
        }

        return document.getElementById(this.id);
    }

    /**
     * @param {MouseEvent} event
     * @param {object} json
     */
    createFromApi(event, json)
    {
        let html = '';

        for (const options of json) {
            if (options['divider'] === true) {
                html += '<div class="dropdown-divider"></div>';
            }

            if (options['url'] !== null) {
                html += '<a class="dropdown-item ' + (options['class'] !== null ? options['class'] : '') + '" href="' + options['url'] + '"';

                if (options['attr'] !== undefined) {
                    for (const attrName in options['attr']) {
                        html += ' ' + attrName + '="' + options['attr'][attrName].replaceAll('"', '&quot;') + '"';
                    }
                }
                html += '>' + options['title'] + '</a>';
            }
        }

        this.createFromClickEvent(event, html);
    }

    /**
     * @param {MouseEvent} event
     * @param {string} html
     */
    createFromClickEvent(event, html)
    {
        const dropdownElement = this.getContextMenuElement();

        if (!dropdownElement.classList.contains('action-dropdown')) {
            dropdownElement.classList.add('action-dropdown');
        }

        dropdownElement.innerHTML = html;
        dropdownElement.style.position = 'fixed';
        dropdownElement.style.top = (event.clientY) + 'px';
        dropdownElement.style.left = (event.clientX) + 'px';

        const dropdownListener = (event) => {
            if (event.target.classList.contains('dropdown-toggle') || event.target.classList.contains('dropdown-divider')) {
                return;
            }
            dropdownElement.classList.remove('d-block');
            if (!dropdownElement.classList.contains('d-none')) {
                dropdownElement.classList.add('d-none');
            }
            dropdownElement.removeEventListener('click', dropdownListener);
            document.removeEventListener('click', dropdownListener);
        };

        dropdownElement.addEventListener('click', dropdownListener);
        document.addEventListener('click', dropdownListener);

        dropdownElement.classList.remove('d-none');
        if (!dropdownElement.classList.contains('d-block')) {
            dropdownElement.classList.add('d-block');
        }

        this.keepInViewport(dropdownElement, event);
    }

    /**
     * The menu has a fixed position, so whatever is outside the viewport cannot be reached by scrolling.
     * Needs to be called after the menu is visible, otherwise it has no size.
     *
     * @param {HTMLElement} element
     * @param {MouseEvent} event
     */
    keepInViewport(element, event)
    {
        const margin = 8;
        const maxLeft = document.documentElement.clientWidth - element.offsetWidth - margin;
        const maxTop = document.documentElement.clientHeight - element.offsetHeight - margin;

        element.style.left = Math.max(margin, Math.min(event.clientX, maxLeft)) + 'px';
        element.style.top = Math.max(margin, Math.min(event.clientY, maxTop)) + 'px';
    }

    /**
     * @param {string} selector
     */
    static createForDataTable(selector)
    {
        [].slice.call(document.querySelectorAll(selector)).map((dataTable) => {
            const actions = dataTable.querySelector('td.actions div.dropdown-menu');
            if (actions === null) {
                return;
            }

            dataTable.addEventListener('contextmenu', (jsEvent) => {
                let target = jsEvent.target;
                while (target !== null) {
                    const tagName = target.tagName.toUpperCase();
                    if (tagName === 'TH' || tagName === 'TABLE' || tagName === 'BODY') {
                        return;
                    }

                    if (tagName === 'TR') {
                        break;
                    }

                    target = target.parentNode;
                }

                if (target === null || !target.matches('table.dataTable tbody tr')) {
                    return;
                }

                const actions = target.querySelector('td.actions div.dropdown-menu');
                if (actions === null) {
                    return;
                }

                jsEvent.preventDefault();

                const contextMenu = new KimaiContextMenu(dataTable.dataset['contextMenu']);
                contextMenu.createFromClickEvent(jsEvent, actions.innerHTML);
            });
        });
    }
}
