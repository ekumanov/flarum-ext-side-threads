import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Select from 'flarum/common/components/Select';

/**
 * A single-tag picker for the destination tag. The tags extension's own picker
 * stores a JSON list; this setting is one id.
 *
 * The admin payload preloads only some tags (the ones the permission grid
 * needs), so the full list is always fetched: otherwise a secondary tag, the
 * usual choice here, has no option and the select shows the first tag instead.
 *
 * Option keys are prefixed: JavaScript lists integer-like object keys first, in
 * numeric order, which would push "None" below every tag.
 */
export default class DestinationTagSetting extends Component {
  oninit(vnode) {
    super.oninit(vnode);

    this.loading = true;

    app.store
      .find('tags')
      .catch(() => {})
      .then(() => {
        this.loading = false;
        m.redraw();
      });
  }

  view() {
    const stream = this.attrs.stream;
    const current = String(stream() || '');
    const options = { none: app.translator.trans('ekumanov-side-threads.admin.settings.tag_none') };

    app.store
      .all('tags')
      .filter((tag) => !tag.parent())
      .sort((a, b) => a.name().localeCompare(b.name()))
      .forEach((tag) => {
        options['tag' + tag.id()] = tag.name() + (tag.isHidden() ? ' ' + app.translator.trans('ekumanov-side-threads.admin.settings.tag_hidden_suffix') : '');
      });

    // Never let a missing option make the select show something else.
    if (current && !options['tag' + current]) {
      options['tag' + current] = this.loading ? '…' : '#' + current;
    }

    return (
      <div className="Form-group">
        <label>{app.translator.trans('ekumanov-side-threads.admin.settings.tag_label')}</label>
        <div className="helpText">{app.translator.trans('ekumanov-side-threads.admin.settings.tag_help')}</div>
        <Select
          value={current ? 'tag' + current : 'none'}
          options={options}
          disabled={this.loading}
          onchange={(value) => stream(value === 'none' ? '' : value.replace(/^tag/, ''))}
        />
      </div>
    );
  }
}
