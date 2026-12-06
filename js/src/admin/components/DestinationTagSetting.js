import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Icon from 'flarum/common/components/Icon';

/**
 * A single-tag picker for the destination tag. The tags extension's own picker
 * stores a JSON list; this setting is one id.
 *
 * The admin payload preloads only some tags (the ones the permission grid
 * needs), so the full list is fetched first, and the picker is not drawn until
 * it is in: a select whose options change under it keeps whichever position
 * was selected (Safari), showing a different tag than the one saved.
 *
 * Each option carries its own `selected` flag rather than relying on the
 * select's value, and the select is rebuilt whenever its option list changes.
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

    return (
      <div className="Form-group">
        <label>{app.translator.trans('ekumanov-side-threads.admin.settings.tag_label')}</label>
        <div className="helpText">{app.translator.trans('ekumanov-side-threads.admin.settings.tag_help')}</div>
        {this.loading ? this.placeholder() : this.select(current, stream)}
      </div>
    );
  }

  placeholder() {
    return (
      <span className="Select">
        <select className="Select-input FormControl" disabled>
          <option>{app.translator.trans('ekumanov-side-threads.admin.settings.tag_loading')}</option>
        </select>
        <Icon name="fas fa-sort" className="Select-caret" />
      </span>
    );
  }

  select(current, stream) {
    const options = [{ value: '', label: app.translator.trans('ekumanov-side-threads.admin.settings.tag_none') }];

    app.store
      .all('tags')
      .filter((tag) => !tag.parent())
      .sort((a, b) => a.name().localeCompare(b.name()))
      .forEach((tag) => {
        options.push({
          value: String(tag.id()),
          label: tag.name() + (tag.isHidden() ? ' ' + app.translator.trans('ekumanov-side-threads.admin.settings.tag_hidden_suffix') : ''),
        });
      });

    // A saved tag that no longer exists is still shown as itself, never as another tag.
    if (current && !options.some((option) => option.value === current)) {
      options.push({ value: current, label: '#' + current });
    }

    return (
      <span className="Select">
        <select
          key={options.map((option) => option.value).join(',')}
          className="Select-input FormControl"
          onchange={(e) => stream(e.target.value)}
        >
          {options.map((option) => (
            <option key={option.value} value={option.value} selected={option.value === current}>
              {option.label}
            </option>
          ))}
        </select>
        <Icon key="caret" name="fas fa-sort" className="Select-caret" />
      </span>
    );
  }
}
