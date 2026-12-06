$(document).ready(function(){
	$('#settings button.edit').on('click', function() {
		$('#settings').find('div').show();
		$('#settings').find('input, .save, .cancel').hide();
		$('#settings').find('.edit, .delete').show();
		$(this).closest('tr').find('div').hide();
		$(this).closest('tr').find('input, .save, .cancel').show();
		$(this).closest('tr').find('.edit, .delete').hide();
	});
});

//Settings
function addSetting(){
	$("#settings #line0, #settings #line0 input, #settings #line0 button").show();
	window.scrollTo(0, $(document).height());
}

function saveSetting(id){
	var data = {};
	$("#settings #line"+id+" input").each(function()
	{
		data[$(this).attr('name')] = $(this).val();
	});
	$.ajax({
		type: "POST",
		//async: false,
		data: data,
		cache: false,
		success: function(data){
			//$('#settings').html(data);
			$('#settings').find('div').show();
			$('#settings').find('input, .save, .cancel').hide();
			$('#settings').find('.edit, .delete').show();
			$("#settings #line"+id+" input").each(function()
			{
				$("#settings #line"+id+" #"+$(this).attr('name')+" div").text(data[$(this).attr('name')]);
				if(!id) location.reload(true);
			});
		}
	});
}

function deleteSetting(id, message){
	var answer = confirm(message);
	if (answer == true) {
		$.ajax({
			type: "POST",
			url: baseUrl+"/"+module+"/"+controller+"/delete"+action+"/id/"+id,
			cache: false,
			success: function(){
				$("#settings #line"+id).hide();
			}
		});
	}
}
