# The visible appointments of a slot are all of them.
s~(public function visible_slot_appointments\(slot \$slot\): array \{\n        return array_values\(array_filter\(\$slot->get_appointments\(\), function \(appointment \$app\) \{\n            )return \$this->permissions->can_see_appointment\(\$app\);~$1return true;~s;
