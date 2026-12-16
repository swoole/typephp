tp_statement:
      X_AWAIT tp_results semi                  { $$ = Await_[$2]; }
;

tp_results:
      plain_variable                           { init($1); }
    | tp_results ',' plain_variable            { push($1, $3); }
;

tp_generic:
      X_STD_GENERIC T_PAAMAYIM_NEKUDOTAYIM identifier_maybe_reserved '<' tp_type_args '>'
          { $$ = GenericType[$3, $5, null]; }
    | X_STD_GENERIC T_PAAMAYIM_NEKUDOTAYIM identifier_maybe_reserved '<' tp_signature ':' tp_type '>'
          { $$ = GenericType[$3, $5, $7]; }
;

tp_type_args:
      tp_type                                  { init($1); }
    | tp_type ',' tp_type                      { $$ = array($1, $3); }
    | tp_type ',' tp_size                      { $$ = array($1, $3); }
    | tp_type ',' '[' tp_dimensions optional_comma ']'
                                               { $$ = array($1, Expr\Array_[$4]); }
;

tp_size:
      T_LNUMBER                                { $$ = $this->parseLNumber($1, attributes(), false); }
;

tp_dimensions:
      tp_size                                  { init(Node\ArrayItem[$1, null, false]); }
    | tp_dimensions ',' tp_size                { push($1, Node\ArrayItem[$3, null, false]); }
;

tp_type:
      name
    | T_ARRAY                                  { $$ = Name[$1]; }
;

tp_signature:
      '(' ')'                                  { $$ = array(); }
    | '(' tp_parameters ')'                    { $$ = $2; }
    | tp_cast                                  { $$ = array(Name[trim($1, "() \t\r\n")]); }
;

tp_parameters:
      tp_type                                  { init($1); }
    | tp_parameters ',' tp_type                { push($1, $3); }
;

tp_cast:
      T_INT_CAST | T_DOUBLE_CAST | T_STRING_CAST | T_BOOL_CAST | T_ARRAY_CAST | T_OBJECT_CAST | T_VOID_CAST
;
