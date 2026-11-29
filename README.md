# Admin Configuration Change Tracking

In version 1.3.0, this module brings development improvements and new features
aimed at providing a better experience when tracking configuration changes in the admin.

### Purpose
The Magento 2 module aims to record the changes made to the configuration
within the admin. It stores data such as the section, which configuration setting of that section
was changed, whether it was verified or reviewed, who made the change, which users
reviewed it, when it was configured and reviewed, and how many times the report was reviewed.

### FEATURES
 * [Database](#database)
 * [Admin Grid](#admin-grid)
 * [Config Change Detection](#config-change-detection)
 * [Configuration Change Review](#configuration-change-review)
 * [Uninstalling the Module](#uninstalling-the-module)
 * [Improvements](#improvements)
 * [Bonus Info](#bonus-info)

## Database
This module creates the database table `devlat_settings_tracker`, which has
the following columns:
 * id (primary key).
 * section (Config section).
 * path (name of the field to which a config value is assigned).
 * configurated_by (stores the ID of the user who made the configuration change).
 * old_value (previous config value).
 * new_value (new config value).
 * verified (boolean that confirms whether the change was reviewed).
 * verified_by (stores, in a JSON array, which users viewed the change details and how many times).
 * configurated_at (moment the config change was made).
 * checked (moment the change was reviewed).

Note that checked defaults to `0000-00-00 00:00:00`, because when the record is created
it must first wait for the change to be reviewed from the admin.

The model, resourceModel and Collection for this table are provided and
are required to manage its data.

## Admin Grid
The grid is located at *Admin > System > Action Logs > Settings Track Logs*.
A menu item had to be created by declaring it in **Devlat_Settings/etc/adminhtml/menu.xml**:
```xml
<add id="Devlat_Settings::config_track_logs"
             title="Settings Track Logs"
             translate="title"
             module="Devlat_Settings"
             sortOrder="30"
             parent="Magento_AsynchronousOperations::system_magento_logging"
             action="config/tracker"
             resource="Devlat_Settings::settings_track_logs"
        />
```
It is placed directly through the parent `parent="Magento_AsynchronousOperations::system_magento_logging"`.

Next, we create the ui_component `devlat_settings_tracker_listing`, declared in
the layout `config_tracker_index.xml`:

```xml
    <referenceContainer name="content">
        <uiComponent name="devlat_settings_tracker_listing" />
    </referenceContainer>
```
The grid styles are loaded automatically from `view/adminhtml/web/css/source/_module.less`;
no `<css>` declaration is needed in the layout.
The grid provides the following:
 * **Filters**: You can filter by: id, section, verified, whether it was reviewed (checked),
and the time range in which it was configured (configurated at).
 * **Search by keyword**: This fulltext field is used to filter the grid items by section.
 * **Mass Action (Actions dropdown)**: We have the mass delete action, with which you can delete
one or more items.
 * **Column Actions**: Contains the following options:
   * **Verify & Update**: Redirects the user to view the details of the configuration change.
   * **Delete**: Deletes the registered tracking item.

**Save View As...** lets you save the current view of the grid. Magento stores the visible
columns, their order and the saved views in the `ui_bookmark` table.

**IMPORTANT:** If you change the grid's columns or their order in the XML and do not see the
changes, delete from the `ui_bookmark` table the items with namespace
`devlat_settings_tracker_listing`, and then refresh the page.

## Config Change Detection
To record the changes made in the admin, we need to detect them through a
plugin, which we declare in the di.xml inside `etc/adminhtml`:
```xml
    <type name="Magento\Config\Model\Config">
        <plugin name="devlat_settings_save_plugin"
                type="Devlat\Settings\Plugin\Setting\Save"
                sortOrder="10" />
    </type>
```
This plugin targets the class `Magento\Config\Model\Config`. In the plugin
we use a *before* on the Save method (that is, before the new configuration is saved
we detect the change and store it in our tracking):
```php
public function beforeSave(
        Config $subject
    ): void
    {

        $section = $subject->getSection();
        $groups = $subject->getGroups();

        $userId = (int)$this->adminSession->getUser()->getId();

        $this->logger->info("Tracking config updates...");
        foreach ($groups as $groupId => $groupData) {
            $this->processGroup("{$section}/{$groupId}", $groupData, $section, $userId);
        }
    }
```
The Save method takes no parameters, so the plugin method returns **void**, since there is
no input that we are altering.

Inside **beforeSave** we get the section (**getSection()**), the groups sent from
the form (**getGroups()**) and the ID of the logged-in admin (adminSession). Then it loops
over the groups and calls processGroup("section/group", ...) for each one.

The processGroup() method loops over the fields of the group.
For each configPath:

- It calls isSensitiveField() to know whether the field is a password or obscure field, or whether it is encrypted.
- If "Use system value" (inherit) was checked:
    - oldValue = getStoredValue(), what is in the database. If it is null, nothing was stored
      and nothing is recorded.
    - newValue = getSystemDefault(), the value from config.xml.
    - If they differ, they are masked (if the field is sensitive) and saveTracker() is called.
- If a regular value was submitted:
    - normalizeConfigValue() converts multiselects (arrays) into a comma-separated string.
    - If the field is sensitive and the value arrives as ******, the user did not touch it and it is skipped.
    - oldValue comes from scopeConfig->getValue(). If the field is sensitive, both values are masked.
    - isSameValue() compares the values (multiselects as lists). If it changed, or if the field is
      sensitive, it calls saveTracker().
- At the end it calls itself with each subgroup (nested groups). It is recursive.

The saveTracker() method creates a Tracker with section, path, user, old/new and verified = 0, and saves it in
devlat_settings_tracker. If something fails, it writes the error to the log.

```php
$oldValue = $this->scopeConfig->getValue($configPath);
$newValue = $data['value'];
if($oldValue != $newValue) {
    try {
        /** @var Tracker $tracker */
        $tracker = $this->trackerFactory->create();
        $tracker->setSection($section);
        $tracker->setPath($configPath);
        $tracker->setConfiguratedBy($userId);
        $tracker->setOldValue($oldValue);
        $tracker->setNewValue($newValue);
        $tracker->setVerified(0);
        $this->trackerResource->save($tracker);

        $this->logger->info("Path value: {$configPath} tracked successfully.");

    } catch (\Exception $e) {
        $this->logger->info('Error: '. $$e->getMessage() );
    }
}
```
This is how the recording is done. The plugin is located at
`Devlat\Settings\Plugin\Setting\Save` so you can review it.

## Configuration Change Review
The DataProvider retrieves the data of the item that was accessed for verification;
the tracker item data is obtained in the class
`Devlat\Settings\Ui\DataProvider\Config`.

To view the configuration change in detail, we had to create a new
ui_component, declared in the layout config_tracker_verify:

```xml
<referenceContainer name="content">
    <uiComponent name="devlat_settings_tracker_verify"/>
</referenceContainer>
```
As with the grid, the styles for this section also come from
`view/adminhtml/web/css/source/_module.less`; no `<css>` declaration is needed in the layout.

The ui_component `devlat_settings_tracker_verify` does not display a form with inputs,
only READONLY data; fields such as *sections, path, configurated_at and verified* are not modified.

The only change that will be updated is Verified, which is done through an ajax call:
```js
$.ajax({
    url: "<?= $block->getUrl('config/ajax/verification')?>",
    type: 'POST',
    dataType: 'json',
    data: {
        id: <?= $block->getTrackerId() ?>,
        form_key: window.FORM_KEY
    },
    showLoader: false,
    success: function(response) {
        console.log(response);
    },
    error: function(xhr) {
        console.log("Error occurred.");
    }
})
```
This code is in a template that was incorporated through a block
inside the ui_component:
```xml
<htmlContent name="group_title">
    <argument name="block" xsi:type="object">Devlat\Settings\Block\Adminhtml\Verification</argument>
</htmlContent>
```

This way, every time the user enters the "Verify & Update" page the ajax runs.
The _Verified_ state keeps its previous value, letting the user know that the item had not been
reviewed before. For example:
if the user views the item for the first time, Verified keeps its previous value **False**; if the user
refreshes the page, Verified shows the value **True**.

## Uninstalling the Module
Uninstalling the module is simple: you can disable it and delete it directly, or
use the module:uninstall command, but keep the following in mind for this module:

* A new command has been developed that the user can run:
`bin/magento devlat:settings:cleanup`. It deletes the `devlat_settings_tracker` table along with all its data.
* The new command asks the user to confirm the action to avoid accidental execution.
* If the user deletes the table, it will no longer be possible to access the grid page, and the user will be redirected to the admin home.

## Improvements
**Save plugin (Plugin/Setting/Save.php)**
- It now only records a change if the value actually changed (isSameValue()). For multiselects,
  it compares the list of values.
- Multiselects are stored as comma-separated text (normalizeConfigValue()).
- Password or encrypted fields are detected with isSensitiveField() and stored in the tracker as
  ******. If the value arrives as asterisks, it is understood that it was not touched and it is not recorded.
- When "Use system value" (inherit) is checked, the change from the stored value to the config.xml
  default is recorded (getStoredValue() and getSystemDefault()).
- Nested subgroups are also processed, because processGroup() is recursive.

**Verification**
- The "mark as verified" logic was moved to a new service, Model/Service/Verifier.php.
  Before, it was duplicated in the AJAX controller.
- The Tracker/Verify controller now verifies when the page is opened, so the counter updates
  by itself. The block and the confirmation template that existed before were removed.
- In verified_by, the last user who verified comes first, and the form shows "Last time
  checked by: …".
- If the ID does not exist, a NoSuchEntityException is thrown and the JSON response includes a clear
  error message.

**Database**
- old_value and new_value changed from varchar(128) to text, so long values are not truncated.
- db_schema_whitelist.json was completed with configurated_by and verified_by.

**Styles**
- The standalone CSS was replaced by view/adminhtml/web/css/source/_module.less, and the <css>
  entries were removed from the layouts.

## Bonus Info
The module uses its own logger to keep track of the actions
performed within it:
 * When updating and confirming that one of the Tracking section items has been verified or reviewed.
 * When recording the configuration change in the Tracking.

A way to style Verified was included, both in the grid
and in the other ui_component where the configuration change info is displayed:

1. First, for the grid, the component is defined in the Verified column:
```xml
<column name="verified" component="Devlat_Settings/js/grid/columns/custom">
    <settings>
        <label translate="true">Verified</label>
        <options class="Magento\Config\Model\Config\Source\Yesno"/>
        <dataType>select</dataType>
        <filter>select</filter>
    </settings>
</column>
```
This is where the bodyTmpl is defined and the script validates the item's status.

2. In the ui_component `devlat_settings_tracker_verify`, as we did in the grid,
we define our template in the verified field:
```xml
<field name="verified" formElement="input">
    <settings>
        <elementTmpl>Devlat_Settings/form/element/verified_bool</elementTmpl>
        <label translate="true">Verified</label>
    </settings>
</field>
...
<field name="verified_by" formElement="input">
<settings>
    <elementTmpl>Devlat_Settings/form/element/list_users_verified</elementTmpl>
    <label translate="true">Verified By</label>
</settings>
</field>
...
```
_verified_bool_ is the template where we define the message to display depending
on the verified state, with a "Yes" or "No".

_list_user_verified_ is the template where we show the list of users who performed a
previous verification.

3. The *Verified by* and *Configurated by* columns were customized to give the grid
a better presentation.
```xml
<column name="configurated_by"
        component="Devlat_Settings/js/grid/columns/configuratedBy"
        class="Devlat\Settings\Ui\Component\Listing\Column\ConfiguratedBy">
    <settings>
        <label translate="true">Configurated By</label>
    </settings>
</column>
...
<column name="verified_by"
        component="Devlat_Settings/js/grid/columns/verifiedBy"
        class="Devlat\Settings\Ui\Component\Listing\Column\VerifiedBy">
    <settings>
        <label translate="true">Verified By</label>
    </settings>
</column>
```
Note that both columns are initially IDs, so
we display the username, which is obtained directly in the `class` through DB queries.

The `component` is useful for validating the data and for the styling that will be
applied to it.


---

I hope this README is helpful and useful for the
development and understanding of the module.

### **Eng. Oscar Rolando Gamboa Acho.** 🇧🇴
