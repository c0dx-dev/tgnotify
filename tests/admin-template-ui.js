// Targeted JS state checks for the actual editor initialization block.
// This is a DOM/CodeMirror fixture, not a browser or iOS compatibility test.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('tgnotify/assets/js/admin.js', 'utf8');
const start = source.indexOf('        var templates = {};');
const end = source.indexOf("        $settings.on( 'click', '.tgnotify-copy-tag'", start);
assert.ok(start >= 0 && end > start, 'editor code boundaries');
const block = source.slice(start, end);
let checks = 0;
function verify(condition, label) { assert.ok(condition, label); ++checks; }
for (const useEditor of [false, true]) {
    const ids = ['tgnotify-order-template', 'tgnotify-cf7-template'];
    const defaults = {
        HTML: {[ids[0]]: '<b>Заказ</b>\n{order_id}', [ids[1]]: '<b>Form</b>\n{all_fields}'},
        MarkdownV2: {[ids[0]]: '*Заказ*\n{order_id}', [ids[1]]: '*Form*\n{all_fields}'}
    };
    const fields = ids.map((id, index) => ({
        id, name: index ? 'tgnotify_cf7_template' : 'tgnotify_order_template',
        value: index ? defaults.HTML[id] : '', handlers: {},
        before(input) { this.hidden = input; },
        removeAttribute(name) { if (name === 'name') this.name = ''; },
        focus() {}
    }));
    const labels = Object.fromEntries(ids.map(id => [id, {label: '', hidden: true}]));
    const counts = ids.map(id => ({dataset: {tgnotifyCount: id}, textContent: ''}));
    const format = {value: 'HTML', handlers: {}};
    const settings = {handlers: {}};
    const editors = {};
    function wrapper(element) {
        return {
            on(event, selector, handler) {
                for (const name of event.split(' ')) element.handlers[name] = handler || selector;
                return this;
            },
            val(value) { if (value === undefined) return element.value; element.value = value; return this; },
            text(value) { element.label = value; return this; },
            prop(name, value) { element[name] = value; return this; },
            attr(name) { return name === 'data-default-label' ? 'Default' : 'Custom'; }
        };
    }
    function $(selector) {
        if (selector === '#tgnotify-parse-mode') return wrapper(format);
        if (selector === '.tgnotify-format-label') return {text() {}};
        if (selector === '[data-tgnotify-template]') return {each(callback) { fields.forEach(field => callback.call(field)); }};
        if (selector === '[data-tgnotify-count]') return {each(callback) { counts.forEach(count => callback.call(count)); }};
        if (typeof selector === 'string') {
            const match = selector.match(/^\[data-tgnotify-template-kind="([^"]+)"\]$/);
            if (match) return wrapper(labels[match[1]]);
            throw Error('Unexpected selector: ' + selector);
        }
        const result = wrapper(selector);
        result[0] = selector;
        return result;
    }
    $.extend = (_, __, value) => JSON.parse(JSON.stringify(value));
    function FormData() {
        return fields.map(field => [field.hidden ? field.hidden.name : field.name,
            field.hidden ? field.hidden.value : field.value]).concat([['tgnotify_parse_mode', format.value]]);
    }
    const wp = {codeEditor: {initialize(wrapped, options) {
        const field = wrapped[0], handlers = {};
        let value = field.value;
        const editor = {
            on(name, callback) { handlers[name] = callback; },
            getValue() { return value; },
            setValue(text) { value = text; if (handlers.change) handlers.change(); },
            save() { field.value = value; },
            getOption(name) { return options.codemirror[name]; },
            setOption(name, value) { options.codemirror[name] = value; },
            focus() {},
            blur() { if (handlers.blur) handlers.blur(); }
        };
        return {codemirror: editor};
    }}};
    const context = {
        $, settings, $settings: wrapper(settings), FormData, URLSearchParams, editors,
        config: {templateDefaults: defaults, codeEditor: useEditor ? {codemirror: {}} : false},
        window: {wp, confirm: () => true}, wp,
        document: {createElement: () => ({}), getElementById: id => fields.find(field => field.id === id)},
        initial: '', updateDirty() {}
    };
    vm.createContext(context);
    vm.runInContext(block, context);
    context.updateEditorLabels();
    const [order, cf7] = fields;
    const persisted = () => Object.fromEntries(new FormData());
    const edit = (field, text) => {
        if (useEditor) editors[field.id].setValue(text);
        else { field.value = text; field.handlers.input(); settings.handlers.input(); }
    };
    const switchFormat = value => { format.value = value; format.handlers.change(); context.updateEditorLabels(); };
    const reset = field => settings.handlers.click.call({dataset: {tgnotifyReset: field.id}});
    const label = useEditor ? 'CodeMirror fixture' : 'textarea fixture';
    verify(order.value === defaults.HTML[order.id] && order.hidden.value === '', label + ': editable default and empty stored value');
    verify(cf7.value === defaults.HTML[cf7.id] && cf7.hidden.value === defaults.HTML[cf7.id], label + ': existing custom equal to default stays custom');
    verify(labels[order.id].label === 'Default' && labels[cf7.id].label === 'Custom', label + ': explicit mode labels');
    verify(counts[0].textContent === Array.from(order.value).length, label + ': visible default count');
    verify(context.initial === new URLSearchParams(new FormData()).toString() && !order.name && !cf7.name, label + ': no dirty state or duplicate successful control');
    switchFormat('MarkdownV2');
    verify(order.value === defaults.MarkdownV2[order.id] && order.hidden.value === '', label + ': default follows format');
    verify(cf7.value === defaults.HTML[cf7.id] && cf7.hidden.value === defaults.HTML[cf7.id], label + ': custom not converted');
    edit(order, '*Custom* 😀\n{order_id}');
    verify(persisted().tgnotify_order_template === '*Custom* 😀\n{order_id}' && labels[order.id].label === 'Custom' &&
        counts[0].textContent === Array.from(order.value).length, label + ': edit persists source and Unicode count');
    switchFormat('HTML');
    verify(order.value === '*Custom* 😀\n{order_id}' && order.hidden.value === order.value, label + ': edited source not converted');
    reset(order);
    verify(order.value === defaults.HTML[order.id] && order.hidden.value === '' && labels[order.id].label === 'Default', label + ': reset restores selected default');
    verify(context.initial === new URLSearchParams(new FormData()).toString(), label + ': restored original settings no longer dirty');
    edit(cf7, '');
    verify(cf7.hidden.value === '', label + ': empty edit stores default sentinel');
    if (useEditor) editors[cf7.id].blur(); else cf7.handlers.blur();
    verify(cf7.value === defaults.HTML[cf7.id] && cf7.hidden.value === '' && labels[cf7.id].label === 'Default', label + ': empty edit restores default on blur');
}
console.log('Admin template JS fixture checks passed: ' + checks);
