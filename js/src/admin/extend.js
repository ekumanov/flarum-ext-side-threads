import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';
import DestinationTagSetting from './components/DestinationTagSetting';

export default [
  new Extend.Admin()
    .permission(
      () => ({
        icon: 'fas fa-code-branch',
        label: app.translator.trans('ekumanov-side-threads.admin.permission.edit_mode'),
        permission: 'ekumanov-side-threads.edit-mode',
      }),
      'moderate'
    )
    .customSetting(function () {
      return <DestinationTagSetting stream={this.setting('ekumanov-side-threads.tag_id', '')} />;
    }, 30)
    .setting(
      () => ({
        setting: 'ekumanov-side-threads.public_badge',
        label: app.translator.trans('ekumanov-side-threads.admin.settings.public_badge_label'),
        help: app.translator.trans('ekumanov-side-threads.admin.settings.public_badge_help'),
        type: 'boolean',
      }),
      20
    )
    .setting(
      () => ({
        setting: 'ekumanov-side-threads.tag_new_discussions',
        label: app.translator.trans('ekumanov-side-threads.admin.settings.tag_new_discussions_label'),
        help: app.translator.trans('ekumanov-side-threads.admin.settings.tag_new_discussions_help'),
        type: 'boolean',
      }),
      10
    ),
];
