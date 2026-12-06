import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Select from 'flarum/common/components/Select';

/**
 * A single-tag picker for the destination tag. The tags extension's own picker
 * stores a JSON list; this setting is one id.
 */
export default class DestinationTagSetting extends Component {
  oninit(vnode) {
    super.oninit(vnode);

    this.loading = !app.store.all('tags').length;

    if (this.loading) {
      app.store.find('tags').then(() => {
        this.loading = false;
        m.redraw();
      });
    }
  }

  view() {
    const stream = this.attrs.stream;
    const options = { '': app.translator.trans('ekumanov-side-threads.admin.settings.tag_none') };

    app.store
      .all('tags')
      .filter((tag) => !tag.parent())
      .forEach((tag) => {
        options[tag.id()] = tag.name() + (tag.isHidden() ? ' ' + app.translator.trans('ekumanov-side-threads.admin.settings.tag_hidden_suffix') : '');
      });

    return (
      <div className="Form-group">
        <label>{app.translator.trans('ekumanov-side-threads.admin.settings.tag_label')}</label>
        <div className="helpText">{app.translator.trans('ekumanov-side-threads.admin.settings.tag_help')}</div>
        <Select value={stream() || ''} options={options} disabled={this.loading} onchange={(value) => stream(value)} />
      </div>
    );
  }
}
