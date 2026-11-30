# The form lists e-mail addresses on the site setting, not the viewer's identity right.
s~if \(!empty\(\$this->_customdata\['showemails'\]\)\) \{~if (get_config('mod_scheduler', 'showemailplain')) {~s;
