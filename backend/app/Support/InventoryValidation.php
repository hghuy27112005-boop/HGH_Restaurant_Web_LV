<?php

namespace App\Support;

use Illuminate\Http\Request;

final class InventoryValidation
{
    public static function validate(Request $request, array $rules): array
    {
        $vi = ['required' => 'Hãy điền đủ thông tin bắt buộc.', 'required_if' => 'Hãy điền đủ thông tin bắt buộc.', 'prohibited' => 'Thông tin này do hệ thống quản lý, không được nhập hoặc sửa tay.', 'in' => 'Hãy chọn một giá trị trong danh sách quy định.', 'exists' => 'Nguyên liệu được chọn không tồn tại.', 'numeric' => 'Giá trị phải là số.', 'integer' => 'Giá trị phải là số nguyên.', 'decimal' => 'Số chữ số thập phân không hợp lệ.', 'gt.numeric' => 'Số lượng hoặc hệ số phải lớn hơn :value.', 'min.numeric' => 'Giá trị tối thiểu là :min.', 'max.numeric' => 'Giá trị tối đa là :max.', 'min.array' => 'Cần ít nhất :min dòng nguyên liệu.', 'max.array' => 'Tối đa :max dòng nguyên liệu.', 'max.string' => 'Nội dung tối đa :max ký tự.', 'string' => 'Nội dung phải là văn bản.', 'array' => 'Danh sách dữ liệu không hợp lệ.', 'boolean' => 'Trạng thái xác nhận không hợp lệ.', 'date' => 'Ngày không hợp lệ.', 'uuid' => 'Mã phiên thao tác không hợp lệ.'];
        $en = ['required' => 'Complete all required fields.', 'required_if' => 'Complete all required fields.', 'prohibited' => 'This value is managed by the system and cannot be entered or edited manually.', 'in' => 'Choose a value from the predefined list.', 'exists' => 'The selected ingredient does not exist.', 'numeric' => 'The value must be a number.', 'integer' => 'The value must be an integer.', 'decimal' => 'The number of decimal places is invalid.', 'gt.numeric' => 'Quantity or conversion must be greater than :value.', 'min.numeric' => 'The minimum value is :min.', 'max.numeric' => 'The maximum value is :max.', 'min.array' => 'At least :min ingredient rows are required.', 'max.array' => 'At most :max ingredient rows are allowed.', 'max.string' => 'Use no more than :max characters.', 'string' => 'The value must be text.', 'array' => 'The data list is invalid.', 'boolean' => 'The confirmation state is invalid.', 'date' => 'The date is invalid.', 'uuid' => 'The operation key is invalid.'];

        $vi['regex'] = 'Mã tìm kiếm chỉ được chứa chữ số và phải đúng độ dài quy định.';
        $en['regex'] = 'Code search fields must contain only digits within the allowed length.';

        $messages = PreferredLanguage::fromRequest($request) === 'en' ? $en : $vi;
        // Laravel's inline size messages use nested type arrays, not dotted rule keys.
        foreach (array_keys($messages) as $key) {
            if (! str_contains($key, '.')) continue;
            [$rule, $type] = explode('.', $key, 2);
            $messages[$rule][$type] = $messages[$key];
            unset($messages[$key]);
        }
        return $request->validate($rules, $messages);
    }
}
