import 'sequra-core-admin-fe/dist/resources/js/sequra-admin.js';

document.addEventListener('DOMContentLoaded', () => {
    SequraFE.state = new SequraFE.StateController(SequraFE._state_controller);
    SequraFE.state.display();
});
