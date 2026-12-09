<?php

namespace App\Lib\Validations;

use App\Helpers\ValidationConstantHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as ValidationValidator;

class TransitMixer
{
    private $request;
    public function __construct(Request $request)
    {
        $this->request = $request;
    }
    public function store(): ValidationValidator
    {
        $validator = Validator::make($this->request->all(), [
                'truck_name' => [
                    'required',
                    'string',
                    'max:255',
                    // A unit name is unique in the whole system (the GPS finds the vehicle by its name), whatever the company.
                    Rule::unique('transit_mixers', 'truck_name') -> ignore($this -> request -> mixerId) -> whereNull('deleted_at')
                ],
                'group_company_id' => [
                    'required',
                    'numeric',
                    'integer'
                ],
                'plate_no' => [
                    'required',
                    'string',
                    Rule::unique('transit_mixers', 'registration_no') -> ignore($this -> request -> mixerId)
                ],
                'driver_code' => [
                    'required',
                    'numeric',
                    'integer',
                    'exists:drivers,id',
                    // One driver drives one truck only.
                    Rule::unique('transit_mixers', 'driver_id') -> ignore($this -> request -> mixerId) -> whereNull('deleted_at')
                ],
                'capacity' => [
                    'required',
                    'numeric',
                    'max:'.ValidationConstantHelper::CAPACITY_MAX_LIMIT
                ],
                'description' => [
                    'nullable',
                    'string'
                ],
            ], [
                'truck_name.unique' => 'A vehicle with this name already exists. A name is unique in the whole system.',
                'driver_code.unique' => 'This driver is already on another truck. A driver can be on one truck only.',
            ]
        );

        return $validator;
    }


    public function storePump(): ValidationValidator
    {
        $validator = Validator::make($this->request->all(), [
                'pump_name' => [
                    'required',
                ],
                'type' => [
                    'required',
                ],
                'pump_capacity' => [
                    'required',
                ],
                'description' => [
                    'nullable',
                    'string'
                ],
                
            ]
        );

        return $validator;
    }
}
