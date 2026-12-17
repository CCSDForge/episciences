function %%FCT_NAME%% (btn, name) {	
	var container = $(btn).closest('div');
	
	var len = $(btn).closest('div').parent().find('.glyphicon').length;
	$(btn).closest('div').parent().find('.glyphicon').each (function (i) {
		if (i != (len -1)) {
			$(this).parent().addClass('disabled');
		}
	});
	
	var inputGroup = $(container).parent().find('.input-group:last');

	$(container).find("span").removeClass("label-primary").addClass("label-warning");
	$(container).find('button').removeClass("btn-primary").addClass("btn-warning");
	
	$(inputGroup).find("input").val($(container).find('input').val());

	var clone = $(inputGroup).find(".glyphicon-plus").closest("span").clone();
	$(inputGroup).find(".glyphicon-plus").closest("span").hide();
	$(clone).find(".glyphicon-plus").removeClass("glyphicon-plus").addClass("glyphicon-ok");
	$(clone).find("button").attr('onclick', '%%VALID%%(this, "'+ name +'");');
	$(clone).find("button").attr('title', %%LABEL_VALIDATE_EDIT%%).attr('aria-label', %%LABEL_VALIDATE_EDIT%%);
	
	$(clone).insertAfter($(inputGroup).find(".glyphicon-plus").closest("span"));
}